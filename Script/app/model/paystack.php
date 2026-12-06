<?php
class PaystackModel extends Model {
    public function apiKey() {
        return config('paystack-secret-key', '') ?: getenv('PAYSTACK_SECRET_KEY');
    }

    public function signingKey() {
        return config('paystack-signing-key', '') ?: getenv('PAYSTACK_WEBHOOK_SECRET');
    }

    public function available($type, $currency) {
        if (!config('enable-paystack', false) || !$this->apiKey() || $currency !== 'GHS') return false;
        if ($type === 'pro' || $type === 'pro-users') {
            return config('paystack-subscriptions', false) &&
                config($type === 'pro' ? 'enable-premium' : 'enable-premium-listeners', false);
        }
        return moduleExists('store') && in_array($type, ['track','album','video'], true) &&
            ($type !== 'video' || moduleExists('video'));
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
        $key = $this->apiKey();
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
        if ($payload !== null && in_array($code, [401,403,422], true)) {
            throw new DomainException('Paystack rejected checkout (HTTP '.$code.')');
        }
        if (!$response || $code >= 500 || $code < 200) throw new RuntimeException('Paystack service unavailable');
        if ($code >= 200 && $code < 300 && ($response['status'] ?? false) === true && is_array($response['data'] ?? null)) return $response['data'];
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
            if (in_array($order['item_type'],['pro','pro-users'],true)) {
                $this->db->query("UPDATE paystack_subscriptions SET state='failed',open_slot=NULL,access_code=NULL WHERE order_id=? AND state='pending'",$order['id']);
            }
            return 'failed';
        }
        if ($status !== 'success') return 'pending';
        if (($data['currency'] ?? '') !== 'GHS' || $order['currency'] !== 'GHS' ||
            ($data['amount'] ?? null) !== $this->pesewas($order)) throw new RuntimeException('Paystack amount or currency mismatch');
        if (in_array($order['item_type'], ['pro','pro-users'], true)) {
            $this->C->model('paystackbilling')->confirmBuyer($order, $data);
        } elseif (!moduleExists('store')) throw new RuntimeException('Store fulfillment unavailable');
        $this->C->model('order')->fulfill($order, 'paystack', $order['id'], $order['amount'], 'GHS');
        return 'paid';
    }

    public function mobileMoney($order, $email, $phone, $provider) {
        if (!is_string($phone) || !preg_match('/^(?:0|\+233)[0-9]{9}$/D', $phone) ||
            !in_array($provider, ['mtn','atl','vod'], true)) throw new DomainException('Invalid Mobile Money details');
        $data = $this->request('/charge', [
            'reference'=>$order['id'], 'amount'=>$this->pesewas($order), 'email'=>$email, 'currency'=>'GHS',
            'mobile_money'=>['phone'=>$phone, 'provider'=>$provider],
        ]);
        if (($data['reference'] ?? '') !== $order['id']) throw new RuntimeException('Unexpected charge reference');
        return $data;
    }

    public function signed($body, $header, $legacyHeader = '') {
        $secret = $this->signingKey();
        if (!$secret) {
            $key = $this->apiKey();
            return $key && is_string($legacyHeader) && hash_equals(hash_hmac('sha512', $body, $key), $legacyHeader);
        }
        if (!is_string($header)) return false;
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
