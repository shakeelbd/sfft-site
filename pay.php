<?php
/**
 * /pay.php — root forwarder for the branded short pay-link.
 *
 * book.php texts/emails customers https://sydneyfixedfaretaxi.com/pay.php?ref=…
 * (short + on our own domain). The real handler lives at /api/pay.php; this
 * one-line include runs it with the correct relative paths (api/pay.php's own
 * __DIR__ resolves to /api, so its require of config.php still works). The
 * ?ref= query string is preserved automatically.
 *
 * Added 2026-06-07 — the texted link pointed at /pay.php (root) but the handler
 * was only at /api/pay.php, so the short link 404'd. This bridges them.
 */
require __DIR__ . '/api/pay.php';
