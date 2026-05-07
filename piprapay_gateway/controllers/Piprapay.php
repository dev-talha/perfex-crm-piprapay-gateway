<?php

defined('BASEPATH') or exit('No direct script access allowed');

class Piprapay extends App_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->library(PIPRAPAY_GATEWAY_MODULE . '/Piprapay_gateway');
    }

    public function verify_payment()
    {
        $invoiceId = (int) $this->input->get_post('invoiceid');
        $hash = (string) $this->input->get_post('hash');
        $ppId = trim((string) $this->input->get_post('pp_id'));

        check_invoice_restrictions($invoiceId, $hash);

        $invoice = $this->db->where('id', $invoiceId)->get(db_prefix() . 'invoices')->row();
        if (!$invoice) {
            set_alert('danger', 'Invoice not found.');
            redirect(site_url());
        }

        try {
            if ($ppId === '') {
                throw new Exception('Missing PipraPay payment reference.');
            }

            $response = $this->piprapay_gateway->verify_remote_payment($ppId);
            if (!$this->piprapay_gateway->is_successful_payment($response)) {
                $status = $this->piprapay_gateway->extract_status($response);
                set_alert('warning', 'Payment is not completed. Current status: ' . $status);
                redirect(site_url('invoice/' . $invoice->id . '/' . $invoice->hash));
            }

            $recorded = $this->record_payment($invoice, $response);
            if ($recorded) {
                set_alert('success', _l('online_payment_recorded_success'));
            } else {
                set_alert('info', 'This payment was already recorded.');
            }
        } catch (Throwable $e) {
            log_activity('PipraPay verify error for invoice #' . $invoiceId . ': ' . $e->getMessage());
            set_alert('danger', $e->getMessage());
        }

        redirect(site_url('invoice/' . $invoice->id . '/' . $invoice->hash));
    }

    public function webhook($webhookKey = '')
    {
        try {
            $payload = $this->piprapay_gateway->read_incoming_payload();
            $ppId = trim((string) ($payload['pp_id'] ?? ''));
            $invoiceId = (int) ($payload['invoiceid'] ?? ($payload['invoice_id'] ?? 0));

            if ($ppId === '') {
                throw new Exception('Missing pp_id in webhook payload.');
            }

            $response = $this->piprapay_gateway->verify_remote_payment($ppId, true);
            $metadata = $this->piprapay_gateway->extract_metadata($response);
            if ($invoiceId < 1) {
                $invoiceId = (int) ($metadata['invoice_id'] ?? 0);
            }

            if ($invoiceId < 1) {
                throw new Exception('Unable to resolve invoice id from webhook.');
            }

            $expectedKey = (string) ($metadata['webhook_key'] ?? '');
            if ($expectedKey === '' || !hash_equals($expectedKey, (string) $webhookKey)) {
                $this->output->set_status_header(403);
                echo 'Forbidden';
                return;
            }

            $invoice = $this->db->where('id', $invoiceId)->get(db_prefix() . 'invoices')->row();
            if (!$invoice) {
                $this->output->set_status_header(404);
                echo 'Invoice not found';
                return;
            }

            if (!$this->piprapay_gateway->is_successful_payment($response)) {
                $this->output->set_status_header(202);
                echo 'Ignored';
                return;
            }

            $recorded = $this->record_payment($invoice, $response);
            $this->output->set_status_header($recorded ? 200 : 208);
            echo $recorded ? 'OK' : 'Already recorded';
        } catch (Throwable $e) {
            log_activity('PipraPay webhook error: ' . $e->getMessage());
            $this->output->set_status_header(400);
            echo 'Webhook error';
        }
    }

    private function record_payment($invoice, array $response)
    {
        $transactionId = $this->piprapay_gateway->extract_transaction_id($response);
        if ($transactionId === '') {
            throw new Exception('Missing PipraPay transaction id.');
        }

        if ($this->piprapay_gateway->payment_exists($transactionId)) {
            return false;
        }

        $amount = $this->piprapay_gateway->extract_amount($response, $invoice);
        $paymentMode = $this->piprapay_gateway->extract_payment_method($response);

        $this->piprapay_gateway->addPayment([
            'amount'        => $amount,
            'invoiceid'     => $invoice->id,
            'paymentmethod' => $paymentMode,
            'transactionid' => $transactionId,
        ]);

        return true;
    }
}
