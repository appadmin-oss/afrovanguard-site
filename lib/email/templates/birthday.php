<?php
/**
 * Template: birthday
 * Vars: first_name, card_line, message, creed_line, role_line, portal_url, button, wishes_line, year
 *
 * The birthday email (ADR 0113) is the member's birthday card (BirthdayGifts::cardPng) come to life:
 * night with a warm glow, a thin gold frame, the seal, the card's confetti falling slowly, "Happy birthday"
 * in spaced gold capitals and their name in cream Cormorant. The pictures are drawn by
 * tools/make-birthday-email-art.py (birthday-head and birthday-foot, each with a still PNG for Outlook);
 * the frame and every word are live, with their card line under the name as on the card. Below, in Afrovanguard's own voice
 * (ADR 0115): their message (BirthdayMessage), a line of the Creed for their new year, the button, and the anthem's call.
 * role_line and wishes_line may be ''.
 */
$subject   = av_t('Happy birthday, {first_name}', $v);
$preheader = av_t('Today the whole Afrovanguard family celebrates you, {first_name}.', $v);
$sans  = "'Source Sans 3','Source Sans Pro',Arial,Helvetica,sans-serif";
$serif = "'Cormorant Garamond',Cormorant,Georgia,'Times New Roman',serif";
$year  = trim((string) ($v['year'] ?? '')) !== '' ? (string) $v['year'] : date('Y');
?>
<tr><td style="padding:8px 0 0;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#111014" style="background:#111014;border-radius:16px;">
<tr><td style="padding:16px;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#111014" style="background:#111014;border:1px solid #896715;border-radius:6px;">
<tr><td align="center" style="padding:0;font-size:0;line-height:0;"><!--[if !mso]><!--><img class="av-art" src="<?= e($v['art_base']) ?>/birthday-head.gif" width="526" height="150" alt="" style="display:block;width:100%;max-width:526px;height:auto;border:0;border-radius:6px 6px 0 0;"><!--<![endif]--><!--[if mso]><img class="av-art" src="<?= e($v['art_base']) ?>/birthday-head.png" width="526" height="150" alt="" style="display:block;width:526px;height:150px;border:0;"><![endif]--></td></tr>
<tr><td class="av-px" align="center" style="padding:6px 32px 0;text-align:center;background-image:radial-gradient(ellipse 42% 40% at 50% 54%,#3A2410 0%,#111014 100%);">
<div style="font-family:<?= $sans ?>;font-size:13px;line-height:18px;font-weight:600;letter-spacing:4px;text-transform:uppercase;color:#F3B416;">Happy birthday</div>
<h1 class="av-name av-rise av-serif" style="margin:10px 0 0;font-family:<?= $serif ?>;font-size:60px;line-height:62px;font-weight:600;color:#F5EDDA;mso-line-height-rule:exactly;"><?= e($v['first_name']) ?></h1>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:20px auto 0;"><tr><td width="48" height="2" bgcolor="#F3B416" style="background:#F3B416;font-size:0;line-height:0;">&nbsp;</td></tr></table>
<?php if (trim((string) ($v['card_line'] ?? '')) !== ''): ?>
<div class="av-serif" style="margin:20px auto 0;max-width:400px;font-family:<?= $serif ?>;font-size:22px;line-height:29px;font-style:italic;color:#F5EDDA;"><?= e($v['card_line']) ?></div>
<?php endif; ?>
</td></tr>
<tr><td align="center" style="padding:6px 0 0;font-size:0;line-height:0;"><!--[if !mso]><!--><img class="av-art" src="<?= e($v['art_base']) ?>/birthday-foot.gif" width="526" height="56" alt="" style="display:block;width:100%;max-width:526px;height:auto;border:0;"><!--<![endif]--><!--[if mso]><img class="av-art" src="<?= e($v['art_base']) ?>/birthday-foot.png" width="526" height="56" alt="" style="display:block;width:526px;height:56px;border:0;"><![endif]--></td></tr>
<tr><td align="center" style="padding:0 0 18px;text-align:center;font-family:<?= $sans ?>;font-size:11px;line-height:16px;font-weight:600;letter-spacing:3px;text-transform:uppercase;color:#C98A0B;">Afrovanguard &middot; <?= e($year) ?></td></tr>
</table>
</td></tr>
</table>
</td></tr>
<tr><td class="av-px" style="padding:36px 40px 0;"><div style="font-family:<?= $sans ?>;font-size:12px;line-height:16px;font-weight:700;letter-spacing:2.5px;text-transform:uppercase;color:#8A6406;">From your Afrovanguard family</div></td></tr>
<tr><td class="av-px" style="padding:12px 40px 0;"><div class="av-ink av-rise2" style="font-family:<?= $sans ?>;font-size:17px;line-height:27px;color:#111827;mso-line-height-rule:exactly;"><?= nl2br(e($v['message'])) ?></div></td></tr>
<?php if (trim((string) ($v['role_line'] ?? '')) !== ''): ?>
<tr><td class="av-px" style="padding:14px 40px 0;"><div class="av-muted" style="font-family:<?= $sans ?>;font-size:15px;line-height:23px;color:#5F636D;"><?= e($v['role_line']) ?></div></td></tr>
<?php endif; ?>
<tr><td class="av-px" style="padding:28px 40px 0;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="av-stone" bgcolor="#FBF4E0" style="background:#FBF4E0;border-radius:12px;">
<tr><td align="center" style="padding:24px 28px 26px;text-align:center;">
<div style="font-family:<?= $sans ?>;font-size:11px;line-height:16px;font-weight:700;letter-spacing:2.5px;text-transform:uppercase;color:#8A6406;">From our Creed, for your new year</div>
<div class="av-ink av-serif" style="margin-top:10px;font-family:<?= $serif ?>;font-size:26px;line-height:32px;font-weight:600;color:#111827;"><span style="color:#C9A24B;">&ldquo;</span><?= e($v['creed_line']) ?><span style="color:#C9A24B;">&rdquo;</span></div>
</td></tr></table>
</td></tr>
<tr><td class="av-px" align="left" style="padding:28px 40px 0;"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="#111827" style="background:#111827;border-radius:8px;">
<!--[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="<?= e($v['portal_url']) ?>" style="height:46px;v-text-anchor:middle;width:260px;" arcsize="18%" stroke="f" fillcolor="#111827"><w:anchorlock/><center style="color:#ffffff;font-family:Arial,sans-serif;font-size:15px;font-weight:bold;"><?= e($v['button']) ?></center></v:roundrect><![endif]-->
<!--[if !mso]><!--><a class="av-btn" href="<?= e($v['portal_url']) ?>" style="display:inline-block;padding:13px 26px;font-family:<?= $sans ?>;font-size:15px;line-height:20px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:8px;"><?= e($v['button']) ?></a><!--<![endif]-->
</td></tr></table></td></tr>
<?php if (trim((string) ($v['wishes_line'] ?? '')) !== ''): ?>
<tr><td class="av-px" style="padding:12px 40px 0;"><div class="av-muted" style="font-family:<?= $sans ?>;font-size:14px;line-height:21px;color:#5F636D;"><?= e($v['wishes_line']) ?></div></td></tr>
<?php endif; ?>
<tr><td class="av-px" style="padding:32px 40px 0;"><div class="av-line" style="border-top:1px solid #E8E6E1;font-size:0;line-height:0;height:1px;">&nbsp;</div></td></tr>
<tr><td class="av-px" style="padding:22px 40px 0;"><div class="av-ink av-serif" style="font-family:<?= $serif ?>;font-size:24px;line-height:30px;font-style:italic;color:#111827;">Africa arise, <?= e($v['first_name']) ?>. Take your place.</div>
<div class="av-muted" style="margin-top:6px;font-family:<?= $sans ?>;font-size:14px;line-height:21px;color:#5F636D;">With love, your Afrovanguard family</div></td></tr>
<tr><td style="height:8px;font-size:0;line-height:0;">&nbsp;</td></tr>
