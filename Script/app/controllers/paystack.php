<?php
class PaystackController extends Controller {
    private function buyerOrder($reference) {
        $order = $this->model('paystack')->order($reference);
        if (!$order || (string)$order['userid'] !== (string)$this->model('user')->authId) {
            http_response_code(404);
            exit;
        }
        return $order;
    }

    public function start() {
        $order = $this->buyerOrder($_POST['order'] ?? '');
        $gateway = $this->model('paystack');
        if (!$gateway->available($order['item_type'], $order['currency'])) {
            http_response_code(409);
            return l('checkout-unavailable');
        }
        // Serialize provider calls even if two different browser sessions submit the same order.
        // MySQL releases the connection-scoped lock on redirects as the PHP request ends.
        $lock = 'paystack-'.$order['id'];
        if (!$this->db->query('SELECT GET_LOCK(?,0)', $lock)->fetchColumn()) {
            return $this->result($order, 'pending');
        }
        try {
            return $this->startLocked($order, $gateway);
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(?)', $lock);
        }
    }

    private function startLocked($order, $gateway) {
        // A single winner initializes this order. Retries always use the same provider reference.
        $claimed = $this->db->query("UPDATE checkout_orders SET provider='paystack' WHERE id=? AND
            provider IS NULL AND state='pending' AND created_at>?", $order['id'], time()-3600)->rowCount();
        $order = $gateway->order($order['id']);
        if ($order['provider'] !== 'paystack') {
            http_response_code(409);
            return l('checkout-unavailable');
        }
        try {
            $subscription = in_array($order['item_type'], ['pro','pro-users'], true);
            if (!$claimed) {
                $state = $gateway->verify($order);
                if ($state !== 'missing' && !($subscription && $state === 'pending')) return $this->result($order,$state);
                if (!$subscription && $order['reference_id']) $this->request->redirect($order['reference_id']);
            }
            $email = $this->model('user')->authUser['email'];
            if ($subscription) {
                $enrollment = $this->model('paystackbilling')->begin($order,$email,$gateway);
                $order = $gateway->order($enrollment['order_id']);
                return $this->render($this->view('payment/paystack-subscribe',compact('enrollment','order')));
            }
            $charge = $gateway->mobileMoney($order,$email,$_POST['phone'] ?? '',$_POST['provider'] ?? '');
            $state = in_array($charge['status'] ?? '', ['success','failed'],true) ? $gateway->verify($order) : 'pending';
            return $this->result($order,$state,$charge['display_text'] ?? '');
        } catch (DomainException $e) {
            error_log($e->getMessage().' for '.$order['id']);
            if ($subscription) $this->db->query("UPDATE paystack_subscriptions SET state='failed',open_slot=NULL WHERE order_id=? AND state='pending' AND access_code IS NULL",$order['id']);
            $this->db->query("UPDATE checkout_orders SET state='failed' WHERE id=? AND provider='paystack' AND state='pending' AND reference_id IS NULL", $order['id']);
            return $this->result($order, 'unavailable');
        } catch (RuntimeException $e) {
            error_log('Paystack initialization unresolved for '.$order['id']);
            return $this->result($order, 'pending');
        }
    }

    public function receipt() {
        $ref = $_GET['reference'] ?? $_GET['trxref'] ?? '';
        if ($this->model('user')->isLoggedIn()) return $this->check($ref);

        // A wallet or bank redirect can return in a browser without the original login.
        // Settle against the saved buyer, then send the visitor to the public home page.
        $gateway = $this->model('paystack');
        $order = $gateway->order($ref);
        if ($order && $order['provider'] === 'paystack' && $order['state'] === 'pending') {
            try {
                $gateway->verify($order);
            } catch (RuntimeException $e) {
                error_log('Paystack return awaiting webhook for '.$order['id']);
            }
        }
        $this->request->redirect(url());
    }

    public function status() {
        return $this->check($_POST['order'] ?? '');
    }

    private function check($reference) {
        $order = $this->buyerOrder($reference);
        if ($order['provider'] !== 'paystack') { http_response_code(404); exit; }
        try {
            $state = $this->model('paystack')->verify($order);
        } catch (RuntimeException $e) {
            error_log('Paystack verification unresolved for '.$order['id']);
            $state = 'pending';
        }
        return $this->result($order, $state);
    }

    private function result($order, $state, $message = '') {
        $release = in_array($order['item_type'],['pro','pro-users'],true) ? url('settings/pro') : Hook::getInstance()->fire('payment.success.url', url(), [$order['item_type'],$order['item_id']]);
        if ($state === 'paid') $this->request->redirect($release);
        $this->setTitle(l('pay-with-paystack'));
        return $this->render($this->view('payment/paystack-status', compact('order','state','release','message')));
    }

    public function manage() {
        $order = $this->buyerOrder($_POST['order'] ?? '');
        $row = $this->model('paystackbilling')->enrollment($order['id']);
        if (!$row || !$row['subscription_code']) { http_response_code(404); return; }
        try {
            $data = $this->model('paystack')->request('/subscription/'.rawurlencode($row['subscription_code']).'/manage/link');
            $link = $data['link'] ?? '';
            if (parse_url($link, PHP_URL_SCHEME) === 'https' && preg_match('/(^|\.)paystack\.(com|co)$/i', parse_url($link, PHP_URL_HOST) ?: '')) {
                $this->request->redirect($link);
            }
        } catch (RuntimeException $e) {
            error_log('Paystack management link unavailable');
        }
        http_response_code(503);
        return l('checkout-unavailable');
    }

    public function webhook() {
        $body = file_get_contents('php://input');
        $gateway = $this->model('paystack');
        if (!$gateway->signed($body, $_SERVER['HTTP_PAYSTACK_SIGNATURE'] ?? '', $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '')) { http_response_code(401); exit; }
        $event = json_decode($body, true);
        if (!is_array($event) || empty($event['event'])) { http_response_code(400); exit; }
        try {
            if ($event['event'] !== 'charge.success') {
                $this->model('paystackbilling')->event($event['event'],$event['data'] ?? [],$gateway);
                return;
            }
            $order = $gateway->order($event['data']['reference'] ?? '');
            if (!$order || $order['provider'] !== 'paystack' || $gateway->verify($order) === 'paid') return;
        } catch (Throwable $e) {
            error_log('Paystack webhook awaiting reconciliation');
        }
        http_response_code(503); // Provider should retry when verification or fulfillment was unavailable.
    }
}
