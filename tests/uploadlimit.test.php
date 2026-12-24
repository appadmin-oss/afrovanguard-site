<?php
/**
 * tests/uploadlimit.test.php — a file too big is said in plain words, before
 * and after it is sent (ADR 0120). The browser side (progress, Cancel upload,
 * the refusal before sending) is checked in tests/a11y/busy-ci.js.
 */
declare(strict_types=1);

$ulSrc = static fn(string $f): string => (string) file_get_contents(AV_ROOT . '/' . $f);

ck('upload limit: php.ini sizes read as bytes', UploadLimit::iniBytes('8M') === 8388608 && UploadLimit::iniBytes('2G') === 2147483648 && UploadLimit::iniBytes('512K') === 524288 && UploadLimit::iniBytes('1000') === 1000);
ck('upload limit: 0, -1 and blank mean no limit', UploadLimit::iniBytes('0') === PHP_INT_MAX && UploadLimit::iniBytes('-1') === PHP_INT_MAX && UploadLimit::iniBytes('') === PHP_INT_MAX);
ck('upload limit: the most one request takes is the smaller of the two limits', UploadLimit::maxBytes('2M', '8M') === 2097152 && UploadLimit::maxBytes('64M', '32M') === 33554432);
ck('upload limit: sizes said the way people say them', UploadLimit::label(2097152) === '2 MB' && UploadLimit::label(1572864) === '1.5 MB' && UploadLimit::label(52428800) === '50 MB' && UploadLimit::label(600 * 1024) === '600 KB');

$ulPost = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => (string) (9 * 1048576)];
ck('upload limit: a form post PHP threw away for its size is caught', UploadLimit::tooBig($ulPost, [], [], '8M'));
ck('upload limit: …not when it is under the limit', !UploadLimit::tooBig(['CONTENT_LENGTH' => (string) (7 * 1048576)] + $ulPost, [], [], '8M'));
ck('upload limit: …not when PHP did read the form (fields present)', !UploadLimit::tooBig($ulPost, ['a' => '1'], [], '8M'));
ck('upload limit: …not for a raw body, which is still readable (JSON, a recording)', !UploadLimit::tooBig(['CONTENT_TYPE' => 'application/octet-stream'] + $ulPost, [], [], '8M') && !UploadLimit::tooBig(['CONTENT_TYPE' => 'application/json'] + $ulPost, [], [], '8M'));
ck('upload limit: …not for a GET', !UploadLimit::tooBig(['REQUEST_METHOD' => 'GET'] + $ulPost, [], [], '8M'));
ck('upload limit: a urlencoded form counts too', UploadLimit::tooBig(['CONTENT_TYPE' => 'application/x-www-form-urlencoded'] + $ulPost, [], [], '8M'));

$ulSmall = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => '3145728'];
ck('upload limit: a file PHP kept out for being over the per-file limit is caught', UploadLimit::tooBig($ulSmall, ['a' => '1'], ['photo' => ['name' => 'a.jpg', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]], '8M'));
ck('upload limit: …and over the form\'s own MAX_FILE_SIZE', UploadLimit::tooBig($ulSmall, [], ['photo' => ['error' => UPLOAD_ERR_FORM_SIZE]], '8M'));
ck('upload limit: …and one of several files under one name', UploadLimit::tooBig($ulSmall, [], ['docs' => ['name' => ['a', 'b'], 'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_INI_SIZE]]], '8M'));
ck('upload limit: a file that arrived, or none chosen, is left to the page', !UploadLimit::tooBig($ulSmall, [], ['photo' => ['error' => UPLOAD_ERR_OK]], '8M') && !UploadLimit::tooBig($ulSmall, [], ['photo' => ['error' => UPLOAD_ERR_NO_FILE]], '8M'));

ck('upload limit: the message names the limit', UploadLimit::message(2097152) === 'That file is too big to upload. The most you can send at once is 2 MB.');
ck('upload limit: a page script gets JSON (a token, X-Requested-With or Accept: json)', UploadLimit::wantsJson(['HTTP_X_CSRF_TOKEN' => 't']) && UploadLimit::wantsJson(['HTTP_ACCEPT' => 'application/json']) && UploadLimit::wantsJson(['HTTP_X_REQUESTED_WITH' => 'fetch']));
ck('upload limit: a classic form gets a page', !UploadLimit::wantsJson(['HTTP_ACCEPT' => 'text/html,application/xhtml+xml']));

$ulGuard = $ulSrc('lib/UploadLimit.php');
ck('upload limit: every request passes the guard, early', str_contains($ulSrc('lib/bootstrap.php'), "require_once __DIR__ . '/UploadLimit.php';\nUploadLimit::guard();"));
ck('upload limit: answered 413, never cached', str_contains($ulGuard, 'http_response_code(413);') && str_contains($ulGuard, "header('Cache-Control: no-store');"));
ck('upload limit: the "Go back" link only goes back to this site', str_contains($ulGuard, "if (!preg_match('#^/|^https?://' . preg_quote((string) (\$_SERVER['HTTP_HOST'] ?? ''), '#') . '/#', \$back)) \$back = '/';"));
ck('upload limit: what it prints is escaped', substr_count($ulGuard, 'htmlspecialchars(') === 2);

ck('upload limit: every shared page tells the browser the limit', str_contains($ulSrc('lib/partials.php'), '<meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>" />'));
ck('upload limit: …outside the token block, so pages that only read get it too',
   strpos($ulSrc('lib/partials.php'), 'av-upload-max') > strpos($ulSrc('lib/partials.php'), "<meta name=\"csrf-token\"") + 60
   && strpos($ulSrc('lib/partials.php'), 'av-upload-max') > strpos($ulSrc('lib/partials.php'), '<?php endif; ?>', strpos($ulSrc('lib/partials.php'), 'csrf-token')));
foreach (['admin/index.php', 'academy/studio/index.php', 'give/manage.php', 'academy/ngv/desk.php'] as $ulP)
    ck("upload limit: $ulP tells the browser the limit", str_contains($ulSrc($ulP), '<meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>">'));

$ulJs = $ulSrc('assets/site/busy.js');
ck('upload: progress is counted (XMLHttpRequest upload events)', str_contains($ulJs, 'x.upload.onprogress = function (e)'));
ck('upload: only uploads a person started, to this site, are taken over', str_contains($ulJs, "if (files.length && typeof input === 'string' && sameOrigin(input) && window.XMLHttpRequest)"));
ck('upload: the page still gets an ordinary Response', str_contains($ulJs, 'var r = new Response(empty ? null : x.response, { status: x.status, statusText: x.statusText, headers: hd });'));
ck('upload: Cancel upload, and the page told it was cancelled', str_contains($ulJs, "uplCancel.textContent = 'Cancel upload';") && str_contains($ulJs, "'AbortError'"));
ck('upload: the page\'s own abort signal still works', str_contains($ulJs, "init.signal.addEventListener('abort', function () { x.abort(); });"));
ck('upload: too big is said when the file is chosen', str_contains($ulJs, "if (!el || el.type !== 'file' || !el.files || !el.files.length || optedOut(el)) return;"));
ck('upload: …and refused before sending, for a script (a 413 the page can read) and for a form', str_contains($ulJs, "{ status: 413, headers: { 'Content-Type': 'application/json' } }") && str_contains($ulJs, 'if (big) { e.preventDefault(); e.stopImmediatePropagation(); refuse(big); return; }'));
ck('upload: the bar fills instead of running', str_contains($ulJs, ".av-busy-bar.det i{animation:none"));
