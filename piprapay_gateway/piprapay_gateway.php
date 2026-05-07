<?php

defined('BASEPATH') or exit('No direct script access allowed');

/*
Module Name: PipraPay Gateway
Description: Redirect-based PipraPay payment gateway for Perfex CRM invoices.
Version: 1.0.1
Requires at least: 2.3.4
Author: OpenAI
Author URI: https://openai.com
*/

define('PIPRAPAY_GATEWAY_MODULE', 'piprapay_gateway');

hooks()->add_action('app_init', 'piprapay_gateway_module_init');
register_activation_hook(PIPRAPAY_GATEWAY_MODULE, 'piprapay_gateway_module_activate');
register_uninstall_hook(PIPRAPAY_GATEWAY_MODULE, 'piprapay_gateway_module_uninstall');

function piprapay_gateway_module_init()
{
    register_payment_gateway('piprapay_gateway', PIPRAPAY_GATEWAY_MODULE);
    register_language_files(PIPRAPAY_GATEWAY_MODULE, [PIPRAPAY_GATEWAY_MODULE]);

    $CI = &get_instance();
    $exclude = (array) $CI->config->item('csrf_exclude_uris');
    $needed = [
        PIPRAPAY_GATEWAY_MODULE . '/piprapay/webhook',
        PIPRAPAY_GATEWAY_MODULE . '/piprapay/webhook/(.*)',
    ];

    foreach ($needed as $uri) {
        if (!in_array($uri, $exclude, true)) {
            $exclude[] = $uri;
        }
    }

    $CI->config->set_item('csrf_exclude_uris', $exclude);
}

function piprapay_gateway_module_activate()
{
    return true;
}

function piprapay_gateway_module_uninstall()
{
    return true;
}
