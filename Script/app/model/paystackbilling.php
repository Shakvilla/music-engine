<?php
class PaystackbillingModel extends Model {
    public function enrollment($orderId) {
        return $this->db->query('SELECT * FROM paystack_subscriptions WHERE order_id=?', $orderId)->fetch(PDO::FETCH_ASSOC);
    }

    public function planAmount($gateway, $code, $term) {
        if (!preg_match('/^PLN_[A-Za-z0-9]{1,86}$/D', $code)) throw new DomainException('Invalid Paystack plan code');
        $plan = $gateway->request('/plan/'.$code);
        if (($plan['plan_code'] ?? '') !== $code || ($plan['currency'] ?? '') !== 'GHS' ||
            ($plan['interval'] ?? '') !== ($term === 'monthly' ? 'monthly' : 'annually') ||
            !is_int($plan['amount'] ?? null) || $plan['amount'] <= 0) {
            throw new DomainException('Check the Paystack plan currency, billing interval and price.');
        }
        return $plan['amount'];
    }

    public function begin($order, $email, $gateway) {
        $product = $order['item_type'];
        $term = $order['item_id'];
        $code = config("paystack-plan-$product-$term", '');
        $amount = $this->planAmount($gateway,$code,$term);
        if ($amount !== $gateway->pesewas($order)) throw new DomainException('Plan price mismatch');
        $this->db->query('INSERT INTO paystack_subscriptions(order_id,userid,product,email,plan_code) VALUES(?,?,?,?,?)
            ON DUPLICATE KEY UPDATE order_id=order_id', $order['id'],$order['userid'],$product,$email,$code);
        $row = $this->db->query('SELECT * FROM paystack_subscriptions WHERE userid=? AND product=? AND open_slot=1',
            $order['userid'],$product)->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['state'] !== 'pending' || $row['plan_code'] !== $code) throw new DomainException('Existing subscription');
        if ($row['access_code']) {
            if ($row['order_id'] !== $order['id']) {
                $previous = $gateway->order($row['order_id']);
                $status = $gateway->verify($previous);
                if ($status === 'failed') return $this->begin($order,$email,$gateway);
                if ($status === 'paid') throw new DomainException('Subscription already paid');
            }
            return $row;
        }
        if ($row['order_id'] !== $order['id']) {
            // A previous initialization may have lost its response. Keep its reference for the retry.
            $previous = $gateway->order($row['order_id']);
            return $this->begin($previous,$row['email'],$gateway);
        }
        $data = $gateway->request('/transaction/initialize', ['email'=>$email,'reference'=>$order['id'],
            'plan'=>$code,'channels'=>['card'],'amount'=>$amount,'currency'=>'GHS','callback_url'=>url('payment/paystack/return')]);
        if (($data['reference'] ?? '') !== $order['id'] || empty($data['access_code'])) throw new RuntimeException('Invalid enrollment response');
        $this->db->query('UPDATE paystack_subscriptions SET access_code=? WHERE order_id=?', $data['access_code'],$order['id']);
        return $this->enrollment($order['id']);
    }

    public function confirmBuyer($order, $data) {
        $row = $this->enrollment($order['id']);
        $plan = $data['plan_object']['plan_code'] ?? ($data['plan']['plan_code'] ?? ($data['plan'] ?? ''));
        $customer = $data['customer']['customer_code'] ?? '';
        if (!$row || !$customer || strcasecmp($row['email'],$data['customer']['email'] ?? '') ||
            $row['plan_code'] !== $plan || ($row['customer_code'] && $row['customer_code'] !== $customer)) {
            throw new RuntimeException('Subscription verification mismatch');
        }
        $this->db->query('UPDATE paystack_subscriptions SET customer_code=? WHERE order_id=?', $customer,$order['id']);
    }

    public function event($event, $data, $gateway) {
        if (!in_array($event,['subscription.create','subscription.disable','subscription.not_renew','invoice.update','invoice.payment_failed'],true)) return;
        $code = $data['subscription']['subscription_code'] ?? ($data['subscription_code'] ?? '');
        if (!$code) return;
        $row = $this->db->query('SELECT * FROM paystack_subscriptions WHERE subscription_code=?',$code)->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $candidate = $this->db->query('SELECT * FROM paystack_subscriptions WHERE email=? AND plan_code=? AND open_slot=1 AND subscription_code IS NULL',
                $data['customer']['email'] ?? '',$data['plan']['plan_code'] ?? '')->fetch(PDO::FETCH_ASSOC);
            if (!$candidate) {
                if ($event !== 'subscription.create' && $this->db->query('SELECT order_id FROM paystack_subscriptions WHERE email=? AND open_slot=1 AND subscription_code IS NULL',
                    $data['customer']['email'] ?? '')->fetchColumn()) throw new RuntimeException('Subscription association pending');
                return;
            }
            if ($event !== 'subscription.create') throw new RuntimeException('Subscription creation pending');
            $order = $gateway->order($candidate['order_id']);
            if ($gateway->verify($order) !== 'paid') throw new RuntimeException('Initial charge pending');
            $row = $this->enrollment($candidate['order_id']);
            if (!$row['customer_code'] || $row['customer_code'] !== ($data['customer']['customer_code'] ?? '')) throw new RuntimeException('Unexpected subscriber');
            $this->db->query("UPDATE paystack_subscriptions SET subscription_code=?,state='active',access_code=NULL WHERE order_id=? AND subscription_code IS NULL",
                $code,$row['order_id']);
            return;
        }
        if ($event === 'subscription.disable') {
            $this->db->query("UPDATE paystack_subscriptions SET state='disabled',open_slot=NULL WHERE subscription_code=?", $code);
        } elseif ($event === 'subscription.not_renew' || $event === 'invoice.payment_failed') {
            $state = $event === 'subscription.not_renew' ? 'non-renewing' : 'attention';
            $this->db->query("UPDATE paystack_subscriptions SET state=? WHERE subscription_code=? AND state IN ('active','attention')",$state,$code);
        } elseif ($event === 'invoice.update' && ($data['paid'] ?? false) && ($data['status'] ?? '') === 'success') {
            $this->renew($row,$data,$gateway);
        }
    }

    private function renew($row, $data, $gateway) {
        $ref = $data['transaction']['reference'] ?? '';
        $end = strtotime($data['period_end'] ?? '');
        if (!$ref || !$end) throw new RuntimeException('Incomplete paid invoice');
        $order = $gateway->order($row['order_id']);
        if ($order['state'] !== 'paid') throw new RuntimeException('Initial charge pending');
        $payment = $gateway->request('/transaction/verify/'.rawurlencode($ref));
        if (($payment['status'] ?? '') !== 'success' || ($payment['reference'] ?? '') !== $ref ||
            ($payment['customer']['customer_code'] ?? '') !== $row['customer_code'] ||
            ($payment['currency'] ?? '') !== 'GHS' || ($payment['amount'] ?? null) !== $gateway->pesewas($order)) {
            throw new RuntimeException('Renewal verification mismatch');
        }
        $this->db->query('START TRANSACTION');
        try {
            $this->db->query('SELECT order_id FROM paystack_subscriptions WHERE order_id=? FOR UPDATE',$order['id'])->fetchColumn();
            if (!$this->db->query('SELECT reference FROM paystack_subscription_invoices WHERE reference=?',$ref)->fetchColumn()) {
                $this->db->query('INSERT INTO paystack_subscription_invoices(reference,order_id,period_end) VALUES(?,?,?)',$ref,$order['id'],$end);
                if ($ref !== $order['id']) {
                    $this->C->model('admin')->addTransaction(['amount'=>$order['base_price'],'type'=>$row['product'],
                        'type_id'=>$order['item_id'],'sale_id'=>$ref,'userid'=>$row['userid'],'email'=>$row['email']]);
                }
                $valid = $this->db->query('SELECT MAX(period_end) FROM paystack_subscription_invoices WHERE order_id=?',$order['id'])->fetchColumn();
                $this->db->query('UPDATE transactions SET valid_time=? WHERE userid=? AND sale_id=?',$valid,$row['userid'],$ref);
                $this->db->query("UPDATE paystack_subscriptions SET state='active' WHERE order_id=? AND state='attention'",$order['id']);
            }
            $this->db->query('COMMIT');
        } catch (Throwable $e) {
            $this->db->query('ROLLBACK');
            throw $e;
        }
    }
}
