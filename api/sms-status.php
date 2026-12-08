<?php
/**
 * api/sms-status.php — GET: report whether Twilio Verify is configured.
 *
 * Used by /test.html to verify the SMS pipeline is wired without actually
 * triggering a (paid) OTP send. Reveals nothing sensitive — only booleans.
 *
 * Response (200):
 *   {
 *     account_sid_set:  true|false,
 *     auth_token_set:   true|false,
 *     verify_sid_set:   true|false,
 *     ready:            true|false   // all three present
 *   }
 */
declare(strict_types=1);
require_once __DIR__ . '/config.php';

$sid     = (string) (env('TWILIO_ACCOUNT_SID')        ?? '');
$token   = (string) (env('TWILIO_AUTH_TOKEN')         ?? '');
$service = (string) (env('TWILIO_VERIFY_SERVICE_SID') ?? '');

json_response([
    'account_sid_set' => $sid     !== '',
    'auth_token_set'  => $token   !== '',
    'verify_sid_set'  => $service !== '',
    'ready'           => ($sid !== '' && $token !== '' && $service !== ''),
]);
