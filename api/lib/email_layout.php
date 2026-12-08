<?php
/**
 * api/lib/email_layout.php
 *
 * Shared SFFT email shell: branded header + footer around any body HTML.
 * Table layout with inline styles only, so it renders in Outlook / Hotmail /
 * Gmail / Apple Mail. Palette matches email-templates/booking-confirmation.php.
 *
 * Usage:
 *   require_once __DIR__ . '/email_layout.php';
 *   $html = sff_email_wrap($bodyHtml);                       // customer email
 *   $html = sff_email_wrap($bodyHtml, ['preheader' => '...']);
 *   $btn  = sff_email_button('Pay A$310 securely', $url);    // CTA button
 *   $box  = sff_email_details([['Pickup', $a], ['Fare', 'A$310']]);
 */

const SFF_EMAIL_PHONE = '02 5301 0062';
const SFF_EMAIL_SITE  = 'sydneyfixedfaretaxi.com';

/** Trip/detail rows in a grey box. $rows = [[label, value-html], ...] (values must be pre-escaped). */
function sff_email_details(array $rows): string {
    $out = '<table cellpadding="8" cellspacing="0" width="100%" style="background:#eef1f4;border-radius:6px;font-size:15px;color:#0e1726;margin:0 0 18px">';
    foreach ($rows as [$label, $value]) {
        $out .= '<tr><td width="35%" style="color:#5a6678">' . htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8')
              . '</td><td>' . $value . '</td></tr>';
    }
    return $out . '</table>';
}

/** Blue call-to-action button (one per email). */
function sff_email_button(string $label, string $url): string {
    return '<p style="margin:0 0 18px" align="center"><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
         . '" style="background:#1e6fd9;color:#ffffff;padding:14px 30px;text-decoration:none;border-radius:6px;font-weight:bold;display:inline-block">'
         . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></p>';
}

/** Wrap body HTML in the branded header + footer. */
function sff_email_wrap(string $bodyHtml, array $opts = []): string {
    $pre = isset($opts['preheader']) && $opts['preheader'] !== ''
        ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . htmlspecialchars((string)$opts['preheader'], ENT_QUOTES, 'UTF-8') . '</div>'
        : '';
    return '<!doctype html><html><body style="margin:0;background:#f4f6f8;font-family:Arial,Helvetica,sans-serif">' . $pre
      . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f6f8"><tr><td align="center" style="padding:20px 10px">'
      . '<table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border:1px solid #eef1f4">'
      // header
      . '<tr><td style="background:#0e1726;padding:22px 28px">'
      . '<div style="color:#ffffff;font-size:20px;font-weight:bold;letter-spacing:1px">SYDNEY FIXED FARE TAXI</div>'
      . '<div style="color:#8fb4ee;font-size:12px;letter-spacing:2px;margin-top:4px">FIXED PRICE &middot; NO METER &middot; NO SURGE</div></td></tr>'
      . '<tr><td style="height:4px;background:#1e6fd9;font-size:0;line-height:0">&nbsp;</td></tr>'
      // body
      . '<tr><td style="padding:28px;color:#0e1726;font-size:15px;line-height:1.6">' . $bodyHtml . '</td></tr>'
      // footer
      . '<tr><td style="background:#eef1f4;padding:16px 28px;color:#5a6678;font-size:12px;line-height:1.6" align="center">'
      . 'Sydney Fixed Fare Taxi &middot; Sydney, NSW &middot; BSP licensed<br>' . SFF_EMAIL_PHONE
      . ' &middot; <a href="https://' . SFF_EMAIL_SITE . '" style="color:#1e6fd9;text-decoration:none">' . SFF_EMAIL_SITE . '</a></td></tr>'
      . '</table></td></tr></table></body></html>';
}
