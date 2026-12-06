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
    foreach (['users','tracks','videos','playlist','playlistentries','purchased','transactions','checkout_orders','paystack_subscriptions','paystack_subscription_invoices','auth_credentials','media_tickets'] as $table) {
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
            return is_callable($this->response) ? ($this->response)($path,$payload) : $this->response;
        }
    };
    $request->setConfig('paystack-secret-key','sk_test_adminfixture');
    expectCheckout($gateway->apiKey() === 'sk_test_adminfixture','admin credential takes precedence');
    $request->setConfig('paystack-secret-key','');
    $request->setConfig('paystack-signing-key','');
    putenv('PAYSTACK_WEBHOOK_SECRET=whsec_fixture');
    $now = time();
    $body = '{"event":"charge.success"}';
    $sign = fn($t) => 't='.$t.',v1=whk_test:'.hash_hmac('sha512',$t.'.'.$body,'whsec_fixture');
    expectCheckout($gateway->signed($body,$sign($now)) && !$gateway->signed($body.' ',$sign($now)) &&
        !$gateway->signed($body,$sign($now-301)), 'raw webhook signature and replay window');
    putenv('PAYSTACK_SECRET_KEY=test-fixture');
    $legacy = hash_hmac('sha512',$body,'test-fixture');
    expectCheckout(!$gateway->signed($body,'',$legacy), 'configured signing secret requires timestamped delivery');
    putenv('PAYSTACK_WEBHOOK_SECRET');
    expectCheckout($gateway->signed($body,'',$legacy) && !$gateway->signed($body.' ','',$legacy) &&
        !$gateway->signed($body,'',''), 'API-key signature verified against exact raw body');
    $request->setConfig('enable-paystack', true);
    $request->setConfig('paystack-subscriptions', false);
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
        $gateway->response = ['reference'=>$id,'status'=>'pay_offline'];
        $gateway->mobileMoney($order,'buyer@example.invalid','0551234567','mtn');
        expectCheckout($gateway->lastPayload['amount'] === 999 && $gateway->lastPayload['currency'] === 'GHS' &&
            $gateway->lastPayload['mobile_money']['provider'] === 'mtn', 'Native Mobile Money request for '.$type);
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
    $billing = $c->model('paystackbilling');
    foreach (['pro','pro-users'] as $product) foreach (['monthly','yearly'] as $term) {
        $id = bin2hex(random_bytes(16));
        $plan = 'PLN_'.substr($id,0,12);
        $request->setConfig("paystack-plan-$product-$term",$plan);
        $db->query("INSERT INTO checkout_orders(id,userid,item_type,item_id,base_price,amount,currency,provider,created_at)
            VALUES(?,1,?,?,10,10,'GHS','paystack',?)",$id,$product,$term,time());
        $order = $gateway->order($id);
        $customer = ['email'=>'buyer@example.invalid','customer_code'=>'CUS_buyer'];
        $gateway->response = function ($path,$payload) use ($plan,$term,$id,$customer) {
            if ($path === '/plan/'.$plan) return ['plan_code'=>$plan,'interval'=>$term === 'monthly' ? 'monthly' : 'annually','amount'=>1000,'currency'=>'GHS'];
            if ($path === '/transaction/initialize') {
                expectCheckout($payload['channels'] === ['card'] && $payload['plan'] === $plan,'card-only plan enrollment');
                return ['reference'=>$id,'access_code'=>'testaccess'];
            }
            return ['status'=>'success','amount'=>1000,'currency'=>'GHS','reference'=>basename($path),'customer'=>$customer,'plan'=>$plan];
        };
        $responses = $gateway->response;
        $gateway->response = ['plan_code'=>$plan,'interval'=>'monthly','amount'=>999,'currency'=>'GHS'];
        try {
            $billing->begin($order,$customer['email'],$gateway);
            throw new RuntimeException('Accepted a mismatched subscription price');
        } catch (DomainException $e) {
            expectCheckout(!$billing->enrollment($id),'plan price mismatch blocks enrollment');
        }
        $gateway->response = $responses;
        $enrollment = $billing->begin($order,$customer['email'],$gateway);
        expectCheckout($enrollment['access_code'] === 'testaccess','popup access code for '.$product.' '.$term);
        $event = ['subscription_code'=>'SUB_'.$id,'customer'=>$customer,'plan'=>['plan_code'=>$plan]];
        expectCheckout($billing->begin($order,$customer['email'],$gateway)['access_code'] === 'testaccess','repeat enrollment resumes existing authorization');
        $billing->event('subscription.create',$event,$gateway);
        $invoice = ['subscription'=>$event,'customer'=>$customer,'transaction'=>['reference'=>'renew-'.$id],'period_end'=>date(DATE_ATOM,time()+86400*60),'status'=>'success','paid'=>true];
        $billing->event('invoice.update',$invoice,$gateway);
        $billing->event('invoice.update',$invoice,$gateway);
        $billing->event('invoice.payment_failed',$invoice,$gateway);
        $billing->event('subscription.not_renew',$event,$gateway);
        $billing->event('subscription.disable',$event,$gateway);
        expectCheckout($billing->enrollment($id)['open_slot'] === null &&
            $db->query('SELECT COUNT(*) FROM transactions WHERE sale_id=?','renew-'.$id)->fetchColumn() == 1 &&
            $db->query('SELECT valid_time FROM transactions WHERE sale_id=?','renew-'.$id)->fetchColumn() == strtotime($invoice['period_end']),
            'paid renewal recorded once and access preserved after cancellation');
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
