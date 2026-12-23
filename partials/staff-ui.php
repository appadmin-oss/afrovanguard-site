<?php
/**
 * partials/staff-ui.php — the one staff UI kit (audit 2026-12-05, finding 18).
 *
 * Six pieces, on the --afg-* tokens (assets/site/tokens.css), so a staff page
 * looks and behaves like every other one:
 *
 *   StaffUi::head()                     tokens + kit CSS + kit JS, once, in <head>
 *   StaffUi::table($cols, $rows, $o)    a table that says what it holds and what "none" means
 *   StaffUi::filterBar($fields, $o)     a GET filter form with a named submit and "Clear filters"
 *   StaffUi::formRow($label, $ctl, ...) a label, its control and its help, tied together
 *   StaffUi::emptyState($title, ...)    what "nothing here" means, and what to do about it
 *   StaffUi::foot()                     the shared confirm dialog and toast, once, before </body>
 *
 * In the page's JS:  StaffUi.toast('Saved', true)   ·   StaffUi.confirm('Void 3 fines?', {go: 'Void 3 fines'}).then(ok => …)
 * A form or button with data-confirm="…" (and data-go="…") asks first, by itself.
 *
 * Every value is escaped unless wrapped in StaffUi::raw(). Button and link
 * labels say what they do — "Show fines", "Void fine" — never a bare "OK" or
 * "Save" (tests/staffui.test.php sweeps for that).
 */
declare(strict_types=1);

final class StaffUiRaw { public function __construct(public readonly string $html) {} }

final class StaffUi
{
    public static function raw(string $html): StaffUiRaw { return new StaffUiRaw($html); }

    private static function h(mixed $v): string
    {
        if ($v instanceof StaffUiRaw) return $v->html;
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function v(string $file): string
    {
        $t = @filemtime(dirname(__DIR__) . $file);
        return $file . ($t ? '?v=' . $t : '');
    }

    public static function head(): string
    {
        return '<link rel="stylesheet" href="' . self::h(self::v('/assets/site/tokens.css')) . '">'
             . '<link rel="stylesheet" href="' . self::h(self::v('/assets/site/staff-ui.css')) . '">'
             . '<script src="' . self::h(self::v('/assets/site/staff-ui.js')) . '" defer></script>';
    }

    /**
     * @param array<string, string|array{label:string, num?:bool, class?:string}> $cols key => heading
     * @param list<array<string, mixed>> $rows   key => cell (escaped unless StaffUi::raw); '_class' sets the row's class
     * @param array{label?:string, empty?:string|StaffUiRaw, class?:string, id?:string} $o  label: what the table holds (required for screen readers)
     */
    public static function table(array $cols, array $rows, array $o = []): string
    {
        if (!$rows) {
            $empty = $o['empty'] ?? 'Nothing here yet.';
            return $empty instanceof StaffUiRaw ? $empty->html : self::emptyState((string) $empty);
        }
        $out = '<div class="sui-scroll"><table class="sui-table' . (isset($o['class']) ? ' ' . self::h($o['class']) : '') . '"'
             . (isset($o['id']) ? ' id="' . self::h($o['id']) . '"' : '')
             . ' aria-label="' . self::h($o['label'] ?? '') . '"><thead><tr>';
        $meta = [];
        foreach ($cols as $k => $c) {
            $c = is_array($c) ? $c : ['label' => $c];
            $cls = trim((!empty($c['num']) ? 'num ' : '') . ($c['class'] ?? ''));
            $meta[$k] = $cls;
            $out .= '<th scope="col"' . ($cls !== '' ? ' class="' . self::h($cls) . '"' : '') . '>' . self::h($c['label']) . '</th>';
        }
        $out .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $out .= '<tr' . (isset($r['_class']) ? ' class="' . self::h($r['_class']) . '"' : '') . '>';
            foreach ($meta as $k => $cls) $out .= '<td' . ($cls !== '' ? ' class="' . self::h($cls) . '"' : '') . '>' . self::h($r[$k] ?? '') . '</td>';
            $out .= '</tr>';
        }
        return $out . '</tbody></table></div>';
    }

    /**
     * A GET filter form. Each field: [name, label, type (text|select|date|check), options (select: value => label),
     * placeholder, wide]. Current values come from $o['values'] (default $_GET).
     * @param array{label:string, submit:string, action?:string, values?:array<string,mixed>} $o
     */
    public static function filterBar(array $fields, array $o): string
    {
        $vals = $o['values'] ?? $_GET;
        $any = false;
        $out = '<form class="sui-filter" method="get" action="' . self::h($o['action'] ?? '') . '" aria-label="' . self::h($o['label']) . '">';
        foreach ($fields as $f) {
            $name = (string) $f['name']; $type = (string) ($f['type'] ?? 'text');
            $val = is_scalar($vals[$name] ?? null) ? (string) $vals[$name] : '';
            if ($val !== '') $any = true;
            if ($type === 'check') {
                $out .= '<label class="sui-check"><input type="checkbox" name="' . self::h($name) . '" value="' . self::h($f['value'] ?? '1') . '"' . ($val !== '' ? ' checked' : '') . '> ' . self::h($f['label']) . '</label>';
                continue;
            }
            $out .= '<label' . (!empty($f['wide']) ? ' class="sui-wide"' : '') . '>' . self::h($f['label']) . ' ';
            if ($type === 'select') {
                $out .= '<select name="' . self::h($name) . '"><option value="">' . self::h($f['any'] ?? 'Any') . '</option>';
                foreach ((array) ($f['options'] ?? []) as $k => $l) $out .= '<option value="' . self::h($k) . '"' . ((string) $k === $val ? ' selected' : '') . '>' . self::h($l) . '</option>';
                $out .= '</select>';
            } else {
                $out .= '<input type="' . ($type === 'date' ? 'date' : 'search') . '" name="' . self::h($name) . '" value="' . self::h($val) . '"'
                      . (isset($f['placeholder']) ? ' placeholder="' . self::h($f['placeholder']) . '"' : '') . '>';
            }
            $out .= '</label>';
        }
        $out .= '<button class="btn" type="submit">' . self::h($o['submit']) . '</button>';
        if ($any) $out .= '<a class="btn" href="?' . self::h(parse_url((string) ($o['action'] ?? ''), PHP_URL_FRAGMENT) !== null ? '#' . parse_url((string) $o['action'], PHP_URL_FRAGMENT) : '') . '">Clear filters</a>';
        return $out . '</form>';
    }

    /** A label, its control and its help. $control must carry id="$for" for the label to point at it. */
    public static function formRow(string $label, string|StaffUiRaw $control, string $help = '', string $for = ''): string
    {
        $hid = $for !== '' && $help !== '' ? $for . '-help' : '';
        $ctl = $control instanceof StaffUiRaw ? $control->html : $control;
        if ($hid !== '' && !str_contains($ctl, 'aria-describedby')) $ctl = preg_replace('/<(input|select|textarea)\b/', '<$1 aria-describedby="' . self::h($hid) . '"', $ctl, 1);
        return '<div class="sui-row">'
             . ($for !== '' ? '<label for="' . self::h($for) . '">' . self::h($label) . '</label>' : '<span class="sui-lbl">' . self::h($label) . '</span>')
             . $ctl
             . ($help !== '' ? '<p class="sui-help"' . ($hid !== '' ? ' id="' . self::h($hid) . '"' : '') . '>' . self::h($help) . '</p>' : '')
             . '</div>';
    }

    /** What "nothing here" means, and — when there is one — what to do about it. */
    public static function emptyState(string $title, string $body = '', ?array $action = null): string
    {
        return '<div class="sui-empty" role="status"><p class="sui-empty-t">' . self::h($title) . '</p>'
             . ($body !== '' ? '<p class="sui-empty-b">' . self::h($body) . '</p>' : '')
             . ($action ? '<a class="btn" href="' . self::h($action['href']) . '">' . self::h($action['label']) . '</a>' : '')
             . '</div>';
    }

    /** The shared confirm dialog and toast region. Once per page, before </body>. */
    public static function foot(): string
    {
        return '<dialog class="sui-confirm" id="suiConfirm" aria-labelledby="suiConfirmT"><form method="dialog">'
             . '<p class="sui-confirm-t" id="suiConfirmT"></p><p class="sui-confirm-b" id="suiConfirmB"></p>'
             . '<label class="sui-confirm-in" id="suiConfirmL" hidden><span id="suiConfirmLt"></span><textarea id="suiConfirmIn" rows="3" maxlength="500"></textarea><span class="sui-confirm-err" id="suiConfirmE" role="alert"></span></label>'
             . '<div class="sui-confirm-f"><button class="btn" value="back" id="suiConfirmBack">Go back</button>'
             . '<button class="btn primary" value="go" id="suiConfirmGo">Confirm</button></div></form></dialog>'
             . '<div class="sui-toast" id="suiToast" role="status" aria-live="polite"></div>';
    }
}
