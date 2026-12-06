<?php
class PaystackModel extends Model {
    public function available($type, $currency) {
        return config('enable-paystack', false) && getenv('PAYSTACK_SECRET_KEY') &&
            getenv('PAYSTACK_WEBHOOK_SECRET') && moduleExists('store') && $currency === 'GHS' &&
            in_array($type, ['track','album','video'], true) && ($type !== 'video' || moduleExists('video'));
    }

    public function order($id) {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) return false;
        return $this->db->query('SELECT * FROM checkout_orders WHERE id=?', $id)->fetch(PDO::FETCH_ASSOC);
    }

    // Order amounts are DECIMAL(14,2), so conversion never passes through a float.
    public function pesewas($order) {
        return (int) str_replace('.', '', $order['amount']);
    }

    public function request($path, $payload = null) {
        $key = getenv('PAYSTACK_SECRET_KEY');
        if (!$key) throw new RuntimeException('Paystack API credential missing');
        $options = [
            'method' => $payload === null ? 'GET' : 'POST',
            'header' => "Authorization: Bearer ".$key."\r\nContent-Type: application/json",
            'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0,
        ];
        if ($payload !== null) $options['content'] = json_encode($payload, JSON_THROW_ON_ERROR);
        $body = @file_get_contents('https://api.paystack.co'.$path, false, stream_context_create(['http'=>$options]));
        $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
        $code = (int) (explode(' ', $headers[0] ?? '')[1] ?? 0);
        $response = is_string($body) ? json_decode($body, true) : null;
        if (!$response || $code >= 500 || $code < 200) throw new RuntimeException('Paystack service unavailable');
        if ($code === 200 && ($response['status'] ?? false) === true && is_array($response['data'] ?? null)) return $response['data'];
        if ($payload === null && in_array($code, [400,404], true) &&
            in_array(strtolower($response['message'] ?? ''), ['transaction not found','transaction reference not found','invalid transaction reference'], true)) return null;
        throw new RuntimeException('Paystack request could not be completed');
    }

    public function verify($order) {
        if ($order['state'] === 'paid') return 'paid';
        $data = $this->request('/transaction/verify/'.$order['id']);
        if ($data === null) return 'missing';
        if (($data['reference'] ?? '') !== $order['id']) throw new RuntimeException('Paystack reference mismatch');
        $status = $data['status'] ?? '';
        if ($status === 'failed') {
            $this->db->query("UPDATE checkout_orders SET state='failed' WHERE id=? AND provider='paystack' AND state='pending'", $order['id']);
            return 'failed';
        }
        if ($status !== 'success') return 'pending';
        if (($data['currency'] ?? '') !== 'GHS' || $order['currency'] !== 'GHS' ||
            ($data['amount'] ?? null) !== $this->pesewas($order)) throw new RuntimeException('Paystack amount or currency mismatch');
        if (!moduleExists('store')) throw new RuntimeException('Store fulfillment unavailable');
        $this->C->model('order')->fulfill($order, 'paystack', $order['id'], $order['amount'], 'GHS');
        return 'paid';
    }

    public function initialize($order, $email) {
        $data = $this->request('/transaction/initialize', [
            'reference'=>$order['id'], 'amount'=>$this->pesewas($order), 'currency'=>'GHS', 'email'=>$email,
            'callback_url'=>url('payment/paystack/return'),
            'metadata'=>['cancel_action'=>url('payment/paystack/return', ['reference'=>$order['id']])],
        ]);
        $url = $data['authorization_url'] ?? '';
        if (($data['reference'] ?? '') !== $order['id'] || !is_string($url) ||
            !preg_match('~^https://checkout\.paystack\.com/[a-zA-Z0-9_-]+$~D', $url) || strlen($url) > 255)
            throw new RuntimeException('Invalid Paystack checkout response');
        $this->db->query("UPDATE checkout_orders SET reference_id=? WHERE id=? AND provider='paystack'",$url,$order['id']);
        return $url;
    }

    public function signed($body, $header) {
        $secret = getenv('PAYSTACK_WEBHOOK_SECRET');
        if (!$secret || !is_string($header)) return false;
        $time = null;
        $signatures = [];
        foreach (explode(',', $header) as $field) {
            $field = trim($field);
            if (preg_match('/^t=(\d+)$/D', $field, $m)) $time = $m[1];
            if (preg_match('/^v1=whk_[^:]+:([a-f0-9]{128})$/D', $field, $m)) $signatures[] = $m[1];
        }
        if ($time === null || abs(time() - (int)$time) > 300) return false;
        $expected = hash_hmac('sha512', $time.'.'.$body, $secret);
        foreach ($signatures as $signature) if (hash_equals($expected, $signature)) return true;
        return false;
    }
}
