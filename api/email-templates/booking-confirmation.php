<?php
/**
 * api/email-templates/booking-confirmation.php
 *
 * Booking confirmation email. Sent immediately after Stripe webhook marks
 * the booking row as `status='confirmed'`. Plain enough to look right in
 * Outlook / Gmail / Apple Mail without JS or modern CSS.
 *
 * Required $vars (passed via sff_send_template_email):
 *   ref        — booking reference, e.g. "SFF-1234"
 *   name       — customer name
 *   pickup     — pickup location (free text or suburb name)
 *   dropoff    — drop-off location
 *   pickup_at  — ISO 8601 datetime string, e.g. "2026-05-20T14:30:00+10:00"
 *   pax        — passenger count
 *   bags       — bag count (int or null)
 *   fare_aud   — fixed fare in AUD (numeric)
 *   phone      — operator phone for the customer to call (defaults to 02 5301 0062)
 *
 * Optional:
 *   notes      — special instructions
 */

$ref       = htmlspecialchars((string)($ref       ?? ''), ENT_QUOTES, 'UTF-8');
$name      = htmlspecialchars((string)($name      ?? 'there'), ENT_QUOTES, 'UTF-8');
$pickup    = htmlspecialchars((string)($pickup    ?? ''), ENT_QUOTES, 'UTF-8');
$dropoff   = htmlspecialchars((string)($dropoff   ?? ''), ENT_QUOTES, 'UTF-8');
$pickup_at_raw = (string)($pickup_at ?? '');
$pax       = (int)   ($pax       ?? 1);
$bags      = isset($bags) ? (int)$bags : null;
$fare      = (float) ($fare_aud  ?? 0);
$phone     = htmlspecialchars((string)($phone ?? '02 5301 0062'), ENT_QUOTES, 'UTF-8');
$notes     = isset($notes) ? htmlspecialchars((string)$notes, ENT_QUOTES, 'UTF-8') : '';

// Format pickup time in AU English. Falls back to raw string if unparseable.
$pickup_when = $pickup_at_raw;
try {
    $tz = new DateTimeZone('Australia/Sydney');
    $dt = new DateTime($pickup_at_raw);
    $dt->setTimezone($tz);
    $pickup_when = $dt->format('l j M Y, g:i A');
} catch (Throwable $_e) { /* keep raw */ }
$pickup_when = htmlspecialchars($pickup_when, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en-AU">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Your Sydney Fixed Fare Taxi booking is confirmed</title>
</head>
<body style="margin:0;padding:0;background:#f4f6f8;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;color:#2a3547;line-height:1.55;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f6f8;padding:30px 14px;">
    <tr>
      <td align="center">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;background:#ffffff;border:1px solid #e3e7ec;border-radius:12px;overflow:hidden;">
          <!-- header bar -->
          <tr>
            <td style="background:#1e6fd9;color:#ffffff;padding:18px 26px;font-size:13px;letter-spacing:0.16em;text-transform:uppercase;font-weight:700;">
              Sydney Fixed Fare Taxi
            </td>
          </tr>

          <tr>
            <td style="padding:34px 26px 6px;">
              <h1 style="margin:0 0 4px;font-size:22px;color:#0e1726;font-weight:700;">Your booking is confirmed</h1>
              <p style="margin:0;color:#5a6678;font-size:14px;">Hi <?= $name ?>, your fare is locked in — we'll be there.</p>
            </td>
          </tr>

          <!-- reference + fare card -->
          <tr>
            <td style="padding:22px 26px 0;">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;background:#e8f1fc;border:1px solid #1e6fd9;border-radius:10px;">
                <tr>
                  <td style="padding:14px 18px;">
                    <div style="font-size:11px;color:#155bb4;letter-spacing:0.2em;text-transform:uppercase;font-weight:700;">Reference</div>
                    <div style="font-size:16px;color:#0e1726;font-weight:600;margin-top:2px;"><?= $ref ?></div>
                  </td>
                  <td align="right" style="padding:14px 18px;">
                    <div style="font-size:11px;color:#155bb4;letter-spacing:0.2em;text-transform:uppercase;font-weight:700;">Fixed fare</div>
                    <div style="font-size:24px;color:#0e1726;font-weight:700;margin-top:2px;">A$<?= number_format($fare, 0) ?></div>
                  </td>
                </tr>
              </table>
            </td>
          </tr>

          <!-- details -->
          <tr>
            <td style="padding:22px 26px 6px;">
              <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;font-size:14px;">
                <tr>
                  <td style="padding:10px 0;border-bottom:1px solid #eef1f4;color:#5a6678;font-size:11px;letter-spacing:0.16em;text-transform:uppercase;font-weight:600;width:120px;vertical-align:top;">Pickup</td>
                  <td style="padding:10px 0;border-bottom:1px solid #eef1f4;color:#0e1726;font-weight:500;"><?= $pickup ?><br><span style="color:#5a6678;font-weight:400;font-size:13px;"><?= $pickup_when ?></span></td>
                </tr>
                <tr>
                  <td style="padding:10px 0;border-bottom:1px solid #eef1f4;color:#5a6678;font-size:11px;letter-spacing:0.16em;text-transform:uppercase;font-weight:600;vertical-align:top;">Drop-off</td>
                  <td style="padding:10px 0;border-bottom:1px solid #eef1f4;color:#0e1726;font-weight:500;"><?= $dropoff ?></td>
                </tr>
                <tr>
                  <td style="padding:10px 0;border-bottom:1px solid #eef1f4;color:#5a6678;font-size:11px;letter-spacing:0.16em;text-transform:uppercase;font-weight:600;vertical-align:top;">Passengers</td>
                  <td style="padding:10px 0;border-bottom:1px solid #eef1f4;color:#0e1726;font-weight:500;"><?= $pax ?><?php if ($bags !== null && $bags > 0): ?> · <?= $bags ?> bag<?= $bags > 1 ? 's' : '' ?><?php endif; ?></td>
                </tr>
                <tr>
                  <td style="padding:10px 0;border-bottom:1px solid #eef1f4;color:#5a6678;font-size:11px;letter-spacing:0.16em;text-transform:uppercase;font-weight:600;vertical-align:top;">Vehicle</td>
                  <td style="padding:10px 0;border-bottom:1px solid #eef1f4;color:#0e1726;font-weight:500;">Clean late-model taxi (Toyota or Lexus)<br><span style="color:#5a6678;font-weight:400;font-size:13px;">Exact vehicle assigned at dispatch.</span></td>
                </tr>
                <?php if ($notes !== ''): ?>
                <tr>
                  <td style="padding:10px 0;color:#5a6678;font-size:11px;letter-spacing:0.16em;text-transform:uppercase;font-weight:600;vertical-align:top;">Notes</td>
                  <td style="padding:10px 0;color:#0e1726;font-weight:500;"><?= $notes ?></td>
                </tr>
                <?php endif; ?>
              </table>
            </td>
          </tr>

          <!-- what happens next -->
          <tr>
            <td style="padding:18px 26px 6px;">
              <div style="background:#eef1f4;border-left:3px solid #1e6fd9;padding:14px 16px;border-radius:4px;font-size:13px;color:#2a3547;line-height:1.65;">
                <strong style="color:#0e1726;">What happens next:</strong><br>
                We'll call you within 15 minutes to confirm pickup details. On the day, your driver will call 10 minutes before pickup. The fare quoted is the fare charged — no meter, no surge.
              </div>
            </td>
          </tr>

          <!-- contact -->
          <tr>
            <td align="center" style="padding:22px 26px 30px;">
              <p style="margin:0 0 12px;color:#5a6678;font-size:13px;">Need to change anything? Call us:</p>
              <a href="tel:<?= str_replace(' ', '', $phone) ?>" style="display:inline-block;background:#1e6fd9;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:8px;font-weight:600;font-size:14px;">Call <?= $phone ?></a>
            </td>
          </tr>

          <!-- footer -->
          <tr>
            <td style="padding:18px 26px;background:#fafbfc;border-top:1px solid #e3e7ec;text-align:center;color:#8b96a6;font-size:11px;line-height:1.6;">
              Sydney Fixed Fare Taxi · Sydney, NSW · BSP licensed<br>
              Fixed fares quoted upfront · No meter · No surge<br>
              <a href="https://sydneyfixedfaretaxi.com/" style="color:#5a6678;text-decoration:none;">sydneyfixedfaretaxi.com</a>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
