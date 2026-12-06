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
            if (!$claimed) {
                $state = $gateway->verify($order);
                if ($state !== 'missing') {
                    if ($state === 'pending' && $order['reference_id']) $this->request->redirect($order['reference_id']);
                    return $this->result($order, $state);
                }
                if ($order['reference_id']) $this->request->redirect($order['reference_id']);
            }
            $checkout = $gateway->initialize($order, $this->model('user')->authUser['email']);
            $this->request->redirect($checkout);
        } catch (RuntimeException $e) {
            error_log('Paystack initialization unresolved for '.$order['id']);
            return $this->result($order, 'pending');
        }
    }

    public function receipt() {
        if (!$this->model('user')->isLoggedIn()) $this->request->redirect(url());
        return $this->check($_GET['reference'] ?? '');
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

    private function result($order, $state) {
        $release = Hook::getInstance()->fire('payment.success.url', url(), [$order['item_type'],$order['item_id']]);
        if ($state === 'paid') $this->request->redirect($release);
        $this->setTitle(l('pay-with-paystack'));
        return $this->render($this->view('payment/paystack-status', compact('order','state','release')));
    }

    public function webhook() {
        $body = file_get_contents('php://input');
        $gateway = $this->model('paystack');
        if (!$gateway->signed($body, $_SERVER['HTTP_PAYSTACK_SIGNATURE'] ?? '')) { http_response_code(401); exit; }
        $event = json_decode($body, true);
        if (!is_array($event) || empty($event['event'])) { http_response_code(400); exit; }
        if ($event['event'] !== 'charge.success') return;
        $order = $gateway->order($event['data']['reference'] ?? '');
        if (!$order || $order['provider'] !== 'paystack') return;
        try {
            if ($gateway->verify($order) === 'paid') return;
        } catch (RuntimeException $e) {
            error_log('Paystack webhook verification unresolved for '.$order['id']);
        }
        http_response_code(503); // Provider should retry when verification or fulfillment was unavailable.
    }
}
