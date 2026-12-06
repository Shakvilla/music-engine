<?php
// Run in the app container. All fixture tables are private to this connection.
if (PHP_SAPI !== 'cli') exit;
define('APP_BASE_PATH', getcwd().'/');
require 'app/request.php';
require 'app/vendor/utils.php';
$_SERVER += ['HTTP_HOST'=>'localhost','REQUEST_URI'=>'/','REQUEST_METHOD'=>'GET','SCRIPT_NAME'=>'/index.php'];
session_start();
function expectCheckout($condition, $description) {
    if (!$condition) throw new RuntimeException($description);
    fwrite(STDERR, "PASS $description\n");
}
Request::instance()->start(function ($request) {
    $c = new Controller($request);
    $request->controller = $c;
    $db = $c->db;
    foreach (['users','tracks','videos','playlist','playlistentries','purchased','transactions','checkout_orders','auth_credentials','media_tickets'] as $table) {
        $schema = $db->query("SHOW CREATE TABLE `$table`")->fetchColumn(1);
        $db->query(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $schema, 1));
    }
    if (!moduleExists('store')) {
        require 'module/store/start.php';
        $request->loadedModules[] = 'store';
    }
    foreach (['buyer','artist'] as $index=>$name) {
        $db->query("INSERT INTO users (id,username,password,email,full_name,user_type,date_created,active,balance)
            VALUES(?,?,'fixture',?,?,1,1,1,0)",$index+1,$name,$name.'@example.invalid',$name);
    }
    $db->query("INSERT INTO tracks (id,userid,title,tag,genre,time) VALUES(1,2,'song','',0,1),(2,2,'album track','',0,1)");
    $db->query("INSERT INTO videos (id,userid,genre,title,time) VALUES(1,2,0,'video',1)");
    $db->query("INSERT INTO playlist (id,userid,name,playlist_type,time) VALUES(1,2,'album',0,1)");
    $db->query("INSERT INTO playlistentries (playlist,track) VALUES(1,2)");
    $c->model('paystack');
    $gateway = new class($c) extends PaystackModel {
        public $response;
        public $lastPayload;
        public function request($path, $payload = null) {
            $this->lastPayload = $payload;
            return $this->response;
        }
    };
    putenv('PAYSTACK_WEBHOOK_SECRET=whsec_fixture');
    $now = time();
    $body = '{"event":"charge.success"}';
    $sign = fn($t) => 't='.$t.',v1=whk_test:'.hash_hmac('sha512',$t.'.'.$body,'whsec_fixture');
    expectCheckout($gateway->signed($body,$sign($now)) && !$gateway->signed($body.' ',$sign($now)) &&
        !$gateway->signed($body,$sign($now-301)), 'raw webhook signature and replay window');
    putenv('PAYSTACK_SECRET_KEY=test-fixture');
    $request->setConfig('enable-paystack', true);
    $request->setConfig('currency', 'GHS');
    $_SESSION['checkout_order'] = str_repeat('a',32);
    $params = ['type'=>'track','typeId'=>1,'price'=>'9.99','detail'=>['title'=>'Fixture','desc'=>'Fixture']];
    expectCheckout(str_contains($c->view('payment/methods', $params + ['checkoutContext'=>'web']), 'payment/paystack/start') &&
        !str_contains($c->view('payment/methods', $params + ['checkoutContext'=>'native']), 'payment/paystack/start'),
        'Paystack appears in web checkout only');
    expectCheckout(!$gateway->available('track','USD') && !$gateway->available('pro','GHS'), 'unsupported purchases stay on existing gateways');
    $request->setConfig('enable-paystack', false);
    expectCheckout(!$gateway->available('track','GHS'), 'switch blocks checkout while outstanding orders remain verifiable');
    $credits = 0;
    foreach (['track','album','video'] as $type) {
        $id = bin2hex(random_bytes(16));
        $db->query("INSERT INTO checkout_orders (id,userid,item_type,item_id,base_price,amount,currency,provider,created_at)
            VALUES(?,1,?,1,10,9.99,'GHS','paystack',?)",$id,$type,time());
        $order = $gateway->order($id);
        $gateway->response = ['reference'=>$id,'authorization_url'=>'https://checkout.paystack.com/test123'];
        $gateway->initialize($order,'buyer@example.invalid');
        expectCheckout($gateway->lastPayload['amount'] === 999 && $gateway->lastPayload['currency'] === 'GHS' &&
            !isset($gateway->lastPayload['channels']), 'GHS quote and merchant-enabled channels for '.$type);
        foreach (['pending'=>'pending','failed'=>'failed','abandoned'=>'pending'] as $status=>$expected) {
            $gateway->response = ['reference'=>$id,'status'=>$status];
            expectCheckout($gateway->verify($order) === $expected, $type.' '.$status.' does not settle');
            if ($status === 'failed') $db->query("UPDATE checkout_orders SET state='pending' WHERE id=?", $id);
        }
        $success = ['reference'=>$id,'status'=>'success','amount'=>999,'currency'=>'GHS'];
        foreach (['currency'=>'USD','amount'=>998,'reference'=>'different'] as $field=>$wrong) {
            $gateway->response = array_replace($success, [$field=>$wrong]);
            try { $gateway->verify($order); } catch (RuntimeException $e) { continue; }
            throw new RuntimeException('Accepted mismatched '.$field);
        }
        $gateway->response = $success;
        $gateway->verify($order);
        $gateway->verify($order); // Simulates both verifiers holding the same pending row.
        expectCheckout($db->query('SELECT COUNT(*) FROM transactions WHERE sale_id=? AND userid=1',$id)->fetchColumn() == 1 &&
            $gateway->order($id)['state'] === 'paid', 'single sale for stored buyer without login: '.$type);
        $credits += 10 * (100 - config('admin-'.$type.'-share',10)) / 100;
    }
    $c->model('user')->authId = 1;
    $c->model('user')->authUser = $c->model('user')->getUser(1);
    expectCheckout($c->model('store::store')->hasPurchased(2,'track',true), 'album purchase grants playback of its artist-owned track');
    require_once 'app/controllers/api.php';
    $request->setConfig('api-access-key','fixture');
    $_GET = ['p'=>'api/fixture/store/purchased','userid'=>'1','key'=>$c->model('user')->issueCredential(1,'mobile')];
    $api = new ApiController($request);
    $request->controller = $api;
    if (!moduleExists('video')) $request->loadedModules[] = 'video';
    foreach (['track'=>'track','album'=>'playlist','video'=>'video'] as $type=>$field) {
        $_GET['type'] = $type;
        $result = json_decode($api->getPurchased(), true);
        expectCheckout(!empty($result[0][$field]['id']), 'mobile Purchased returns '.$type);
    }
    expectCheckout(abs($credits - $db->query('SELECT balance FROM users WHERE id=2')->fetchColumn()) < 0.001 &&
        $db->query('SELECT COUNT(*) FROM purchased WHERE userid=1')->fetchColumn() == 3, 'all artist credits and buyer entitlements recorded once');
});
