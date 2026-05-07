<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Piprapay_gateway extends App_gateway
{
    public bool $processingFees = false;

    public function __construct()
    {
        parent::__construct();

        $this->setId('piprapay');
        $this->setName('PipraPay');
        $this->setSettings([
            [
                'name'          => 'api_key',
                'label'         => 'PipraPay API Key',
                'type'          => 'input',
                'encrypted'     => true,
            ],
            [
                'name'          => 'base_url',
                'label'         => 'PipraPay Base URL',
                'type'          => 'input',
                'default_value' => 'https://sandbox.piprapay.com',
            ],
            [
                'name'          => 'currency',
                'label'         => 'Currency Code',
                'type'          => 'input',
                'default_value' => 'BDT',
            ],
            [
                'name'          => 'description_dashboard',
                'label'         => 'settings_paymentmethod_description',
                'type'          => 'textarea',
                'default_value' => 'Pay invoice {invoice_number} via PipraPay',
            ],
        ]);
    }

    public function process_payment($data)
    {
        $invoice = $data['invoice'] ?? null;
        if (!$invoice) {
            set_alert('danger', 'Invoice data is missing.');
            redirect(site_url());
        }

        try {
            $contact = $this->resolve_invoice_contact($invoice);
            $amount = number_format((float) ($data['amount'] ?? 0), 2, '.', '');

            if ((float) $amount <= 0) {
                throw new Exception('Invalid invoice amount.');
            }

            $webhookKey = app_generate_hash();
            $returnUrl = site_url(PIPRAPAY_GATEWAY_MODULE . '/piprapay/verify_payment?invoiceid=' . $invoice->id . '&hash=' . $invoice->hash);
            $cancelUrl = site_url('invoice/' . $invoice->id . '/' . $invoice->hash);
            $webhookUrl = site_url(PIPRAPAY_GATEWAY_MODULE . '/piprapay/webhook/' . $webhookKey);

            $payload = [
                'full_name'    => $this->format_contact_name($contact),
                'email_mobile' => $this->resolve_contact_channel($contact),
                'amount'       => $amount,
                'metadata'     => [
                    'invoice_id'  => (int) $invoice->id,
                    'invoice_hash'=> (string) $invoice->hash,
                    'webhook_key' => $webhookKey,
                    'amount'      => $amount,
                ],
                'redirect_url' => $returnUrl,
                'return_type'  => 'GET',
                'cancel_url'   => $cancelUrl,
                'webhook_url'  => $webhookUrl,
                'currency'     => $this->get_currency_code($invoice),
            ];

            $response = $this->request('POST', $this->get_checkout_endpoint(), $payload);
            $redirectUrl = $this->extract_checkout_url($response);
            if ($redirectUrl === '') {
                throw new Exception('PipraPay did not return a valid checkout URL.');
            }

            redirect($redirectUrl);
        } catch (Throwable $e) {
            log_activity('PipraPay initialization error for invoice #' . ($invoice->id ?? '0') . ': ' . $e->getMessage());
            set_alert('danger', $e->getMessage());
            redirect(site_url('invoice/' . $invoice->id . '/' . $invoice->hash));
        }
    }

    public function verify_remote_payment($ppId, $fromWebhook = false)
    {
        $ppId = trim((string) $ppId);
        if ($ppId === '') {
            throw new Exception('Missing PipraPay payment reference.');
        }

        if ($fromWebhook) {
            $this->validate_optional_webhook_header();
        }

        return $this->request('POST', $this->get_verify_endpoint(), [
            'pp_id' => $ppId,
        ]);
    }

    public function read_incoming_payload()
    {
        $raw = file_get_contents('php://input');
        $json = json_decode((string) $raw, true);
        if (is_array($json)) {
            return $json;
        }

        $payload = $this->ci->input->post(null, true);
        if (is_array($payload) && !empty($payload)) {
            return $payload;
        }

        $payload = $this->ci->input->get(null, true);
        return is_array($payload) ? $payload : [];
    }

    public function is_successful_payment(array $response)
    {
        $status = strtolower($this->extract_status($response));
        return in_array($status, ['completed', 'complete', 'paid', 'success', 'successful'], true);
    }

    public function extract_status(array $response)
    {
        $candidates = [
            $response['status'] ?? '',
            $response['payment_status'] ?? '',
            $response['data']['status'] ?? '',
            $response['data']['payment_status'] ?? '',
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return 'unknown';
    }

    public function extract_metadata(array $response)
    {
        $metadata = $response['metadata'] ?? ($response['data']['metadata'] ?? []);
        return is_array($metadata) ? $metadata : [];
    }

    public function extract_transaction_id(array $response)
    {
        $candidates = [
            $response['transaction_id'] ?? '',
            $response['trx_id'] ?? '',
            $response['pp_id'] ?? '',
            $response['id'] ?? '',
            $response['data']['transaction_id'] ?? '',
            $response['data']['trx_id'] ?? '',
            $response['data']['pp_id'] ?? '',
            $response['data']['id'] ?? '',
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    public function extract_amount(array $response, $invoice = null)
    {
        $metadata = $this->extract_metadata($response);
        $candidates = [
            $response['amount'] ?? null,
            $response['paid_amount'] ?? null,
            $response['data']['amount'] ?? null,
            $response['data']['paid_amount'] ?? null,
            $metadata['amount'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate)) {
                return number_format((float) $candidate, 2, '.', '');
            }
        }

        if ($invoice && isset($invoice->total_left_to_pay) && is_numeric($invoice->total_left_to_pay)) {
            return number_format((float) $invoice->total_left_to_pay, 2, '.', '');
        }

        throw new Exception('Unable to determine the paid amount from PipraPay response.');
    }

    public function extract_payment_method(array $response)
    {
        $candidates = [
            $response['payment_method'] ?? '',
            $response['method'] ?? '',
            $response['gateway_name'] ?? '',
            $response['data']['payment_method'] ?? '',
            $response['data']['method'] ?? '',
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '') {
                return 'PipraPay - ' . $candidate;
            }
        }

        return 'PipraPay';
    }

    public function payment_exists($transactionId)
    {
        return (bool) $this->ci->db
            ->where('transactionid', $transactionId)
            ->count_all_results(db_prefix() . 'invoicepaymentrecords');
    }

    private function request($method, $endpoint, array $payload)
    {
        $apiKey = trim((string) $this->decryptSetting('api_key'));
        if ($apiKey === '') {
            throw new Exception('PipraPay API key is not configured.');
        }

        $baseUrl = $this->normalize_base_url($this->getSetting('base_url'));
        if ($baseUrl === '') {
            throw new Exception('PipraPay base URL is not configured.');
        }

        $url = $baseUrl . $endpoint;
        $json = json_encode($payload);
        if ($json === false) {
            throw new Exception('Failed to encode PipraPay payload.');
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Content-Length: ' . strlen($json),
                'mh-piprapay-api-key: ' . $apiKey,
            ],
        ]);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno) {
            throw new Exception('PipraPay request failed: ' . $error);
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            throw new Exception('Invalid PipraPay response received.');
        }

        if ($statusCode >= 400) {
            $message = $decoded['message'] ?? ($decoded['error'] ?? ('HTTP ' . $statusCode));
            throw new Exception('PipraPay API error: ' . $message);
        }

        return $decoded;
    }

    private function get_checkout_endpoint()
    {
        $baseUrl = $this->normalize_base_url($this->getSetting('base_url'));
        if (stripos($baseUrl, '/api') !== false) {
            return '/checkout/redirect';
        }

        return '/api/checkout/redirect';
    }

    private function get_verify_endpoint()
    {
        $baseUrl = $this->normalize_base_url($this->getSetting('base_url'));
        if (stripos($baseUrl, '/api') !== false) {
            return '/verify-payment';
        }

        return '/api/verify-payment';
    }

    private function extract_checkout_url(array $response)
    {
        $candidates = [
            $response['pp_url'] ?? '',
            $response['checkout_url'] ?? '',
            $response['payment_url'] ?? '',
            $response['redirect_url'] ?? '',
            $response['url'] ?? '',
            $response['data']['pp_url'] ?? '',
            $response['data']['checkout_url'] ?? '',
            $response['data']['payment_url'] ?? '',
            $response['data']['redirect_url'] ?? '',
            $response['data']['url'] ?? '',
        ];

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
        }

        return '';
    }

    private function validate_optional_webhook_header()
    {
        $headers = [];
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
        }
        if (!is_array($headers)) {
            $headers = [];
        }

        $normalized = [];
        foreach ($headers as $key => $value) {
            $normalized[strtolower((string) $key)] = (string) $value;
        }
        if (isset($_SERVER['HTTP_MH_PIPRAPAY_API_KEY'])) {
            $normalized['mh-piprapay-api-key'] = (string) $_SERVER['HTTP_MH_PIPRAPAY_API_KEY'];
        }

        $incoming = trim((string) ($normalized['mh-piprapay-api-key'] ?? ''));
        $configured = trim((string) $this->decryptSetting('api_key'));
        if ($incoming !== '' && $configured !== '' && !hash_equals($configured, $incoming)) {
            throw new Exception('Invalid PipraPay webhook API key.');
        }
    }

    private function resolve_invoice_contact($invoice)
    {
        if (is_client_logged_in()) {
            $contact = $this->ci->clients_model->get_contact(get_contact_user_id());
            if ($contact) {
                return $contact;
            }
        }

        return $this->ci->db
            ->where('userid', $invoice->clientid)
            ->where('active', 1)
            ->order_by('is_primary', 'DESC')
            ->limit(1)
            ->get(db_prefix() . 'contacts')
            ->row();
    }

    private function format_contact_name($contact)
    {
        $first = trim((string) ($contact->firstname ?? ''));
        $last = trim((string) ($contact->lastname ?? ''));
        $name = trim($first . ' ' . $last);
        return $name !== '' ? $name : 'Perfex CRM Customer';
    }

    private function resolve_contact_channel($contact)
    {
        $email = trim((string) ($contact->email ?? ''));
        if ($email !== '') {
            return $email;
        }

        $phone = trim((string) ($contact->phonenumber ?? ''));
        if ($phone !== '') {
            return $phone;
        }

        return 'no-reply@example.com';
    }

    private function get_currency_code($invoice)
    {
        $configured = trim((string) $this->getSetting('currency'));
        if ($configured !== '') {
            return $configured;
        }

        if (isset($invoice->currency_name) && trim((string) $invoice->currency_name) !== '') {
            return trim((string) $invoice->currency_name);
        }

        return 'BDT';
    }

    private function normalize_base_url($url)
    {
        return rtrim(trim((string) $url), '/');
    }
}
