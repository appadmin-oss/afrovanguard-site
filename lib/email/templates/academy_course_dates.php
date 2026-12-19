<?php
/**
 * Template: academy_course_dates  (Academy · card frame)
 * One template for the three emails a course's dates send (lib/LmsDrip::sweepSchedule, ADR 0077):
 * enrolment has opened, the course has started, the course ends in two days.
 * Vars: first_name, subject, heading, lead, course_title, when_label, when, button, url
 */
$frame     = 'card';
$subject   = (string) $v['subject'];
$preheader = (string) $v['lead'];
?>
<tr><td class="av-px" style="padding:20px 40px 0;text-align:left;"><h1 class="av-h1 av-rise av-ink av-serif" style="margin:0;font-family:'Cormorant Garamond',Cormorant,Georgia,'Times New Roman',serif;font-size:34px;line-height:38px;font-weight:600;color:#111827;mso-line-height-rule:exactly;"><?= e($v['heading']) ?></h1></td></tr>
<tr><td class="av-px" style="padding:16px 40px 0;text-align:left;"><div class="av-ink" style="font-family:'Source Sans 3','Source Sans Pro',Arial,Helvetica,sans-serif;font-size:16px;line-height:25px;color:#111827;mso-line-height-rule:exactly;"><?= e($v['first_name']) ?>, <?= e($v['lead']) ?></div></td></tr>
<tr><td class="av-px" style="padding:22px 40px 0;text-align:left;"><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" class="av-stone" bgcolor="#F5F3EF" style="background:#F5F3EF;border-radius:10px;"><tr><td style="padding:4px 18px;"><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" class="av-line" style=""><tr><td class="av-muted" style="padding:11px 0;font-family:'Source Sans 3','Source Sans Pro',Arial,Helvetica,sans-serif;font-size:14px;line-height:20px;color:#5F636D;">Course</td><td class="av-ink" align="right" style="padding:11px 0 11px 16px;font-family:'Source Sans 3','Source Sans Pro',Arial,Helvetica,sans-serif;font-size:14px;line-height:20px;font-weight:600;color:#111827;text-align:right;"><?= e($v['course_title']) ?></td></tr></table><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" class="av-line" style="border-top:1px solid #E8E6E1;"><tr><td class="av-muted" style="padding:11px 0;font-family:'Source Sans 3','Source Sans Pro',Arial,Helvetica,sans-serif;font-size:14px;line-height:20px;color:#5F636D;"><?= e($v['when_label']) ?></td><td class="av-ink" align="right" style="padding:11px 0 11px 16px;font-family:'Source Sans 3','Source Sans Pro',Arial,Helvetica,sans-serif;font-size:14px;line-height:20px;font-weight:600;color:#111827;text-align:right;font-variant-numeric:tabular-nums;"><?= e($v['when']) ?> (Lagos time)</td></tr></table></td></tr></table></td></tr>
<tr><td class="av-px" style="padding:26px 40px 0;text-align:left;"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="#111827" style="background:#111827;border-radius:8px;">
<!--[if mso]><v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="<?= e($v['url']) ?>" style="height:44px;v-text-anchor:middle;width:230px;" arcsize="18%" stroke="f" fillcolor="#111827"><w:anchorlock/><center style="color:#ffffff;font-family:Arial,sans-serif;font-size:15px;font-weight:bold;"><?= e($v['button']) ?></center></v:roundrect><![endif]-->
<!--[if !mso]><!--><a class="av-btn" href="<?= e($v['url']) ?>" style="display:inline-block;padding:12px 22px;font-family:'Source Sans 3','Source Sans Pro',Arial,Helvetica,sans-serif;font-size:15px;line-height:20px;font-weight:700;color:#ffffff;text-decoration:none;border-radius:8px;"><?= e($v['button']) ?></a><!--<![endif]-->
</td></tr></table></td></tr>
<tr><td style="height:40px;font-size:0;line-height:0;">&nbsp;</td></tr>
