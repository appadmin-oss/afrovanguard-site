<?php require_once dirname(__DIR__) . '/lib/StudioSections.php'; /* the one list of sections: the sidebar below and the roles in app.js */ ?>
<?php require_once dirname(__DIR__) . '/lib/Bio.php'; /* Bio::MAX, the one bio limit (ADR 0050) */ ?>
<?php require_once dirname(__DIR__) . '/partials/staff-ui.php'; /* the staff UI kit: confirm dialog, toast, table, empty state (audit 2026-12-05, finding 18) */ ?>
<!DOCTYPE html>
<html lang="en-NG" data-theme="light">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="robots" content="noindex, nofollow" />
  <title>Studio — Afrovanguard</title>
  <script>(function(){try{var t=localStorage.getItem('av.theme');if(t)document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
  <link href="/assets/site/fonts.css" rel="stylesheet" />
<link href="/assets/site/tokens.css" rel="stylesheet" />
  <link href="/diary/diary.css" rel="stylesheet" />
  <link href="/admin/admin.css" rel="stylesheet" />
  <link href="/admin/site.css?v=<?= (int) @filemtime(__DIR__ . '/site.css') ?>" rel="stylesheet" />
  <link href="/admin/learners.css?v=<?= (int) @filemtime(__DIR__ . '/learners.css') ?>" rel="stylesheet" />
  <link href="/admin/panels.css?v=<?= (int) @filemtime(__DIR__ . '/panels.css') ?>" rel="stylesheet" />
  <link href="/assets/site/av-tokens.css" rel="stylesheet" />
  <link href="/assets/site/avc-photo.css" rel="stylesheet" />
  <?= StaffUi::head() ?>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/site/busy.js') ?>" defer></script>
</head>
<body class="studio">
  <?php /* First thing Tab reaches. The Studio shows one <main> at a time (the
           others are hidden), so the link lands on #studio-main just before
           them and app.js moves focus on into whichever is showing. */ ?>
  <a href="#studio-main" class="skip-link" data-studio-skip>Skip to main content</a>
  <header class="studio-bar">
    <div class="studio-brand">
      <button type="button" class="studio-burger" id="studioBurger" aria-label="Studio sections" aria-controls="studioSide" aria-expanded="false" hidden><span></span><span></span><span></span></button>
      <span class="brand-wordmark"><span class="wm-1">Afro</span><span class="wm-2">vanguard</span></span> <span class="studio-tag">Studio</span>
    </div>
    <div class="studio-actions">
      <button class="icon-btn theme-toggle" id="themeToggle" aria-label="Toggle theme" title="Toggle theme">
        <svg class="sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>
        <svg class="moon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/></svg>
      </button>
      <button class="btn btn-outline btn-sm find-open" id="findOpen" type="button" aria-haspopup="dialog" aria-keyshortcuts="Control+K Meta+K" aria-label="Find a screen" hidden><svg class="hdr-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg><span class="hdr-label">Find</span> <kbd class="hdr-label">Ctrl K</kbd></button>
      <a class="btn btn-outline btn-sm view-site" href="/diary/" target="_blank" rel="noopener" aria-label="View site (opens in a new tab)"><span class="hdr-label">View site</span> <span aria-hidden="true">↗</span></a>
      <button class="btn btn-outline btn-sm" id="logoutBtn" aria-label="Log out" hidden><svg class="hdr-ico hdr-ico-only" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg><span class="hdr-label">Log out</span></button>
    </div>
  </header>

  <!-- Left sidebar — grouped sections (data-tab preserved; driven by app.js) -->
  <aside class="studio-side" id="studioSide">
    <nav class="studio-nav" id="tabs" aria-label="Studio sections" hidden>
<?= StudioSections::navHtml() ?>    </nav>
  </aside>
  <div class="studio-scrim" id="studioScrim" hidden></div>

  <main class="studio-login" id="loginView">
    <div class="login-card">
      <div class="login-brand"><span class="brand-wordmark"><span class="wm-1">Afro</span><span class="wm-2">vanguard</span></span> <span class="studio-tag">Studio</span></div>
      <h1>Sign in to Studio</h1>
      <p>Enter your admin access token to manage the Diary, Academy &amp; site.</p>
      <form id="loginForm" novalidate>
        <label class="login-field">
          <span class="login-label">Admin token</span>
          <span class="login-input-wrap">
            <input type="password" id="tokenInput" placeholder="••••••••••••••••" autocomplete="current-password" autofocus required />
            <button type="button" class="login-eye" id="tokenToggle" aria-label="Show token" aria-pressed="false">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7z"/><circle cx="12" cy="12" r="3"/></svg>
            </button>
          </span>
        </label>
        <button class="btn btn-primary login-submit" type="submit" id="loginBtn">Sign in</button>
      </form>
      <p class="login-msg" id="loginMsg" role="alert"></p>
      <p class="login-foot"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg> Access is rate-limited and logged.</p>
    </div>
  </main>

  <!-- THE SECOND FACTOR (lib/AdminMfa). Shown to somebody who holds a Studio
       role but has not finished signing in: they either set one up (once) or
       enter a code. Neither is a way past the other. -->
  <main class="studio-login" id="mfaView" hidden>
    <div class="login-card">
      <div class="login-brand"><span class="brand-wordmark"><span class="wm-1">Afro</span><span class="wm-2">vanguard</span></span> <span class="studio-tag">Studio</span></div>

      <div id="mfaEnrol" hidden>
        <h1>Set up your second step</h1>
        <p>The Studio reaches every member record, so it asks for a code from your phone as well as your password. Scan this with Google Authenticator, 1Password, or any authenticator app.</p>
        <div class="mfa-qr" id="mfaQr" role="img" aria-label="Your authenticator setup code, as a QR code"></div>
        <p class="login-label">Or type this key in by hand</p>
        <p><code id="mfaSecret" class="mfa-secret"></code></p>
        <div id="mfaCodes" hidden>
          <p class="login-label">Your backup codes — <b>save these now</b></p>
          <p class="muted">Each works once, if you ever lose your phone. This is the only time they are shown. Without them, another Super Admin has to reset your second step for you.</p>
          <ul class="mfa-codes" id="mfaCodeList"></ul>
          <button class="btn btn-outline btn-sm" type="button" id="mfaCopyCodes">Copy the codes</button>
        </div>
        <button class="btn btn-primary login-submit" type="button" id="mfaEnrolBtn">Set it up</button>
        <button class="btn btn-primary login-submit" type="button" id="mfaEnrolDone" hidden>I have saved them — enter a code</button>
      </div>

      <div id="mfaCode" hidden>
        <h1>Enter your code</h1>
        <p>The six digits from your authenticator app. A backup code works here too.</p>
        <form id="mfaForm" novalidate>
          <label class="login-field">
            <span class="login-label">Code</span>
            <input type="text" id="mfaInput" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9A-Za-z-]{6,9}" placeholder="123456" autofocus required>
          </label>
          <button class="btn btn-primary login-submit" type="submit" id="mfaVerifyBtn">Verify code</button>
        </form>
      </div>

      <p class="login-msg" id="mfaMsg" role="alert"></p>
      <p class="login-foot"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg> Wrong codes are counted and paused; every attempt is logged.</p>
    </div>
  </main>

  <div id="studio-main" tabindex="-1" data-skip-target></div>
  <!-- DIARY LIST -->
  <!-- OVERVIEW (landing dashboard) -->
  <main class="studio-main" id="overviewView" hidden>
    <div class="studio-head">
      <div><h1>Overview</h1><p class="muted">What is waiting on you first, then the site at a glance — content, people and delivery health.</p></div>
      <button class="btn btn-outline btn-sm" id="ovRefreshBtn">Refresh</button>
    </div>

    <div class="ov-alert" id="ovMailAlert" hidden></div>

    <!-- Waiting on you (lib/StudioToday.php): every queue that needs a person, first. -->
    <section class="ov-today" id="ovToday" aria-labelledby="ovTodayH">
      <div class="ov-today-head"><h2 id="ovTodayH">Waiting on you</h2>
        <div class="ov-today-filter" role="group" aria-label="Show">
          <button type="button" class="subtab active" data-today-filter="all" aria-pressed="true">All</button>
          <button type="button" class="subtab" data-today-filter="mine" aria-pressed="false">Mine</button>
          <button type="button" class="subtab" data-today-filter="unassigned" aria-pressed="false">Unassigned</button>
          <button type="button" class="subtab" data-today-filter="late" aria-pressed="false">Late</button>
        </div></div>
      <p class="sr-only" id="ovTodayCount" role="status" aria-live="polite"></p>
      <ul class="ov-today-list" id="ovTodayList"><li class="muted">Loading…</li></ul>
    </section>

    <!-- Report §21: what needs a decision, above what merely happened. -->
    <section class="brief" id="ovBrief" aria-labelledby="ovBriefH" hidden>
      <div class="brief-head">
        <h2 id="ovBriefH">Leadership brief</h2>
        <div class="brief-tools">
          <label class="brief-period"><span class="sr-only">Period</span>
            <select id="ovBriefPeriod">
              <option value="week">This week</option>
              <option value="month">This month</option>
              <option value="day">Today</option>
            </select>
          </label>
          <button class="btn btn-outline btn-sm" id="ovBriefRun">Generate now</button>
        </div>
      </div>
      <div id="ovBriefBody"></div>
    </section>

    <div class="ov-grid" id="ovGrid"></div>

    <div class="ov-row">
      <div class="ov-panel">
        <h3>Quick actions</h3>
        <div class="ov-actions">
          <button class="btn btn-primary btn-sm" data-go="entries" data-then="new">+ New diary entry</button>
          <button class="btn btn-outline btn-sm" data-go="moderation">Review moderation</button>
          <button class="btn btn-outline btn-sm" data-go="academy">Manage Academy</button>
          <button class="btn btn-outline btn-sm" data-go="members">View members</button>
        </div>
      </div>
      <div class="ov-panel">
        <h3>Delivery &amp; system</h3>
        <p class="ov-health" id="ovHealth"><span class="muted">Checking…</span></p>
        <button class="btn btn-outline btn-sm" data-go="system">Open System health →</button>
      </div>
    </div>
  </main>

  <main class="studio-main" id="entriesView" hidden>
    <div class="studio-head">
      <div><h1>Diary entries</h1><p class="muted" id="cloudinaryNote"></p></div>
      <div class="editor-actions">
        <input class="entry-find" type="search" id="entryFind" aria-label="Find an entry by name or reference code"
               placeholder="Find by name or code (AVD-2608-0003)" autocomplete="off" />
        <button class="btn btn-outline" id="wpImportBtn" title="Migrate posts from a WordPress export file">↧ Import from WordPress</button>
        <button class="btn btn-primary" id="newBtn">+ New entry</button>
      </div>
    </div>
    <p class="muted tiny" id="entryFindNote" hidden></p>
    <div class="entry-list" id="entryList"></div>
  </main>

  <!-- WordPress import modal -->
  <div class="modal-backdrop" id="wpModal" hidden>
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="wpModalTitle">
      <div class="modal-top"><h2 id="wpModalTitle">Import from WordPress</h2><button class="icon-x" id="wpClose" aria-label="Close">×</button></div>
      <div class="modal-body">
        <p class="muted" style="margin:0 0 14px">In WordPress: <strong>Tools → Export → Posts → Download Export File</strong>, then upload that <code>.xml</code> here. Post slugs are preserved, so old <code>/blog/…</code> links keep working. Re-importing is safe — entries update by slug instead of duplicating.</p>
        <label class="fld"><span>WordPress export file (.xml)</span>
          <input type="file" id="wpFile" accept=".xml,text/xml,application/xml" />
        </label>
        <div class="grid2">
          <label class="fld"><span>Publish state</span>
            <select id="wpStatus"><option value="as-is">Keep WordPress state (publish/draft)</option><option value="draft">Import all as drafts</option><option value="published">Publish all</option></select>
          </label>
          <label class="fld checkbox" style="align-self:end"><input type="checkbox" id="wpPages" /> <span>Include pages too</span></label>
        </div>
        <p class="muted tiny" style="margin:6px 0 0">Tip: keep your <code>wp-content/uploads/</code> folder after removing WordPress so in-article images keep loading.</p>
        <div id="wpResult" class="wp-result" hidden></div>
      </div>
      <div class="modal-foot">
        <button class="btn btn-outline" id="wpDryRun">Preview (dry run)</button>
        <button class="btn btn-primary" id="wpRun">Import</button>
      </div>
    </div>
  </div>

  <!-- DIARY EDITOR -->
  <main class="studio-main" id="editorView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="backBtn">← All entries</button>
      <div class="editor-actions">
        <a class="btn btn-outline btn-sm" id="previewLink" target="_blank" rel="noopener" hidden>Preview the entry ↗</a>
        <button class="btn btn-outline btn-sm" id="embedBtn" title="Insert an embed">＋ Embed</button>
        <button class="btn btn-outline btn-sm" id="qaBtn" title="Insert a question & answer">＋ Q&amp;A</button>
        <button class="btn btn-outline btn-sm" id="saveDraftBtn">Save draft</button>
        <button class="btn btn-primary btn-sm" id="publishBtn">Publish</button>
      </div>
    </div>
    <form id="editorForm" class="editor-grid">
      <div class="editor-main">
        <label class="fld"><span>Title</span><input id="f_title" placeholder="Headline of the entry" required /></label>
        <label class="fld"><span>Standfirst / excerpt</span><textarea id="f_dek" rows="2" placeholder="One-sentence summary shown on cards, search and social."></textarea></label>
        <label class="fld"><span>Body</span></label>
        <textarea id="f_body"></textarea>
      </div>
      <aside class="editor-side">
        <div class="side-card">
          <h3>Publishing</h3>
          <label class="fld"><span>Status</span><select id="f_status"><option value="draft">Draft</option><option value="published">Published</option></select></label>
          <label class="fld"><span>Style</span><select id="f_format"><option value="standard">Standard article</option><option value="qa">Q &amp; A / Interview</option><option value="feature">Feature (cinematic cover)</option></select></label>
          <label class="fld"><span>Slug</span><input id="f_slug" placeholder="auto-from-title" /></label>
          <label class="fld"><span>Published date</span><input id="f_date" type="date" /></label>
          <label class="fld checkbox"><input type="checkbox" id="f_featured" /> <span>Feature on the Diary home</span></label>
        </div>
        <div class="side-card">
          <h3>Classification</h3>
          <label class="fld"><span>Category</span><input id="f_category" list="catList" placeholder="e.g. Field Notes" /><datalist id="catList"></datalist></label>
          <label class="fld"><span>Series (optional)</span><input id="f_series" list="seriesList" placeholder="e.g. Building Alimosho" /><datalist id="seriesList"></datalist></label>
          <label class="fld"><span>Part # in series</span><input id="f_series_part" type="number" min="0" placeholder="e.g. 1" /></label>
          <label class="fld"><span>Author(s)</span><input id="f_authors" placeholder="The Afrovanguard Team" /></label>
          <label class="fld"><span>Read time (min, optional)</span><input id="f_read" type="number" min="1" placeholder="auto" /></label>
          <label class="fld"><span>Card gradient</span><select id="f_gradient">
            <option value="g-gold">Gold</option><option value="g-ink">Ink</option><option value="g-sunset">Sunset</option><option value="g-sky">Sky</option><option value="g-green">Green</option></select></label>
        </div>
        <div class="side-card">
          <h3>Cover image</h3>
          <div class="cover-preview" id="coverPreview"><span>No cover yet</span></div>
          <input type="file" id="coverFile" accept="image/*" hidden />
          <div class="cover-actions"><button type="button" class="btn btn-outline btn-sm" id="coverBtn">Upload cover</button><button type="button" class="btn btn-outline btn-sm" id="coverClear" hidden>Remove</button></div>
          <input id="f_cover" type="hidden" />
          <p class="muted tiny">Used on cards, the article hero, and the auto social card.</p>
        </div>
        <div class="side-card" id="f_refWrap" hidden>
          <h3>Reference code</h3>
          <p class="entry-ref" id="f_ref" style="font-size:15px"></p>
          <p class="muted tiny">This entry's permanent identifier. Quote it to identify the entry — it does not change when you edit the slug, title or date, and <code>/diary/&lt;code&gt;</code> always resolves here.</p>
        </div>
        <div class="side-card">
          <h3>Audio narration</h3>
          <div class="audio-preview" id="audioPreview"><span>No audio yet</span></div>
          <input type="file" id="audioFile" accept="audio/*" hidden />
          <div class="cover-actions">
            <button type="button" class="btn btn-outline btn-sm" id="audioBtn">Upload audio</button>
            <button type="button" class="btn btn-outline btn-sm" id="audioClear" hidden>Remove</button>
          </div>
          <label class="fld"><span>…or paste an audio URL</span><input id="f_audio" type="url" placeholder="https://…/narration.mp3" /></label>
          <p class="muted tiny">Adds a “Listen to this story” player to the top of the post — an author-recorded narration or podcast version. MP3, M4A, OGG or WAV.</p>
        </div>
        <div class="side-card">
          <h3>Related entries</h3>
          <div id="relatedBox" class="related-box"></div>
        </div>
      </aside>
    </form>
  </main>

  <!-- ACADEMY LIST -->
  <main class="studio-main" id="academyView" hidden>
    <div class="studio-head">
      <div><h1>Academy programmes</h1><p class="muted">Courses shown on /academy/. For full curriculum, quizzes &amp; learners, use the dedicated console.</p></div>
      <div class="editor-actions">
        <a class="btn btn-outline" href="/academy/studio/" target="_blank" rel="noopener">Open Academy Studio ↗</a>
        <button class="btn btn-primary" id="newCourseBtn">+ New programme</button>
      </div>
    </div>
    <div class="ac-tools" role="search">
      <input type="search" id="acFind" placeholder="Find a programme" aria-label="Find a programme" autocomplete="off" />
      <select id="acShow" aria-label="Show"><option value="">All</option><option value="published">Published</option><option value="draft">Drafts</option></select>
      <span class="muted" id="acCount" aria-live="polite"></span>
    </div>
    <div class="entry-list" id="courseList"></div>
  </main>

  <!-- ACADEMY EDITOR -->
  <main class="studio-main" id="summitView" hidden>
    <div class="studio-head">
      <div><h1>Summit</h1><p class="muted">Seat claims from <a href="/academy/dns/" target="_blank" rel="noopener">the DNS &rsquo;26 page</a>. Every claim is saved here whether or not its confirmation email got out &mdash; the <strong>Emailed</strong> column says which.</p></div>
      <div class="sum-head-actions">
        <button class="btn btn-outline btn-sm" id="sumExport">Export CSV</button>
        <button class="btn btn-primary btn-sm" id="sumResendAll" hidden>Send unsent confirmations</button>
      </div>
    </div>
    <div class="ov-alert ov-alert-warn" id="sumMailAlert" hidden></div>
    <div class="sum-counts" id="sumCounts"></div>
    <div class="sum-filters">
      <input id="sumQ" type="search" placeholder="Search name, email, phone or organisation&hellip;" />
      <select id="sumMail">
        <option value="">All claims</option>
        <option value="sent">Emailed</option>
        <option value="failed">Not emailed</option>
      </select>
    </div>
    <div id="sumList"></div>
  </main>

  <main class="studio-main" id="courseEditorView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="acBackBtn">← All programmes</button>
      <div class="editor-actions">
        <a class="btn btn-outline btn-sm" id="acPreviewLink" target="_blank" rel="noopener" hidden>Preview the course ↗</a>
        <button class="btn btn-outline btn-sm" id="acSaveDraftBtn">Save draft</button>
        <button class="btn btn-primary btn-sm" id="acPublishBtn">Publish</button>
      </div>
    </div>
    <form id="courseForm" class="editor-grid">
      <div class="editor-main">
        <label class="fld"><span>Programme title</span><input id="c_title" placeholder="e.g. Techome" required /></label>
        <label class="fld"><span>Summary</span><textarea id="c_summary" rows="2" placeholder="One or two sentences for the catalogue card."></textarea></label>
        <label class="fld"><span>Description</span></label>
        <textarea id="c_body"></textarea>
        <label class="fld"><span>Outcomes (one per line)</span><textarea id="c_outcomes" rows="4" placeholder="What learners will gain…"></textarea></label>
      </div>
      <aside class="editor-side">
        <div class="side-card">
          <h3>Publishing</h3>
          <label class="fld"><span>Status</span><select id="c_status"><option value="draft">Draft</option><option value="published">Published</option></select></label>
          <label class="fld"><span>Slug</span><input id="c_slug" placeholder="auto-from-title" /></label>
          <label class="fld"><span>Sort order</span><input id="c_sort" type="number" value="0" /></label>
          <label class="fld checkbox"><input type="checkbox" id="c_featured" /> <span>Feature on the Academy home</span></label>
        </div>
        <div class="side-card">
          <h3>Access &amp; enrolment</h3>
          <label class="fld"><span>Access type</span><select id="c_access">
            <option value="open">Open · free, no account</option>
            <option value="tracked">Tracked · free, sign in to track</option>
            <option value="membership">Members only</option>
            <option value="paid">Paid programme</option>
            <option value="restricted">Restricted · locked to selected members / pass</option>
          </select></label>
          <label class="fld" id="c_price_ngn_wrap" hidden><span>Price (₦, one-time)</span><input id="c_price_ngn" type="number" min="0" step="500" value="0" placeholder="e.g. 15000" /></label>
          <label class="fld" id="c_pass_wrap" hidden><span>Pass code (optional)</span><input id="c_pass_code" placeholder="e.g. cohort-2026" />
            <span class="muted" style="font-size:12px">Any member holding this pass can open the course. Leave blank to allow only the members you add below.</span></label>
          <div class="fld" id="c_access_grants_wrap" hidden>
            <span>Members with access</span>
            <div class="grant-add" style="display:flex;gap:8px;margin:4px 0 8px">
              <input id="c_grant_email" type="email" placeholder="member@email.com" style="flex:1" />
              <button type="button" class="btn btn-outline btn-sm" id="c_grant_btn">Grant</button>
            </div>
            <ul id="c_grant_list" class="grant-list" style="list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:5px"></ul>
          </div>
          <div class="fld" id="c_team_wrap">
            <span>Teaching team</span>
            <p id="c_team_nolead" role="alert" hidden style="margin:4px 0;padding:6px 8px;border-radius:8px;background:#fdecea;color:#8a1c12;font-size:12px"><strong>No lead: nobody can grade this course.</strong> Add a lead instructor below.</p>
            <ul id="c_team_list" style="list-style:none;margin:4px 0 8px;padding:0;display:flex;flex-direction:column;gap:5px"></ul>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
              <input id="c_team_email" type="email" placeholder="name@email.com" aria-label="Email of the person to add" style="flex:1;min-width:150px" />
              <select id="c_team_role" aria-label="Their role"></select>
              <button type="button" class="btn btn-outline btn-sm" id="c_team_add">Add</button>
            </div>
            <p id="c_team_msg" role="status" class="muted" style="font-size:12px;margin:4px 0 0"></p>
            <p class="muted" style="font-size:12px;margin:2px 0 0">Someone without an Academy account is emailed an invitation. Each person teaches from <code>/academy/teach/</code>. Only admins change the team.</p>
          </div>
        </div>
        <div class="side-card">
          <h3>Details</h3>
          <label class="fld"><span>Category</span><input id="c_category" placeholder="Technology / Creative / Leadership" /></label>
          <label class="fld"><span>Level</span><input id="c_level" placeholder="Beginner / Advanced" /></label>
          <label class="fld"><span>Format</span><select id="c_format"><option>In-person</option><option>Online</option><option>Hybrid</option></select></label>
          <label class="fld"><span>Duration</span><input id="c_duration" placeholder="12 weeks" /></label>
          <label class="fld"><span>Price</span><input id="c_price" placeholder="Free" /></label>
          <label class="fld"><span>Location</span><input id="c_location" placeholder="Alimosho, Lagos" /></label>
          <label class="fld"><span>Apply / programme URL</span><input id="c_cta" placeholder="https://…" /></label>
          <label class="fld"><span>Card gradient</span><select id="c_gradient">
            <option value="g-gold">Gold</option><option value="g-ink">Ink</option><option value="g-sunset">Sunset</option><option value="g-sky">Sky</option><option value="g-green">Green</option></select></label>
        </div>
        <div class="side-card">
          <h3>Cover image</h3>
          <div class="cover-preview" id="cCoverPreview"><span>No cover yet</span></div>
          <input type="file" id="cCoverFile" accept="image/*" hidden />
          <div class="cover-actions"><button type="button" class="btn btn-outline btn-sm" id="cCoverBtn">Upload cover</button><button type="button" class="btn btn-outline btn-sm" id="cCoverClear" hidden>Remove</button></div>
          <input id="c_cover" type="hidden" />
        </div>
      </aside>
    </form>
  </main>

  <!-- ACADEMY CURRICULUM -->
  <main class="studio-main" id="curriculumView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="curBackBtn">← All programmes</button>
      <div><h1 id="curTitle">Curriculum</h1></div>
      <button class="btn btn-primary btn-sm" id="addModuleBtn">+ Add module</button>
    </div>
    <div id="moduleList" class="module-admin-list"></div>
  </main>

  <!-- LESSON EDITOR -->
  <main class="studio-main" id="lessonEditorView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="lesBackBtn">← Curriculum</button>
      <div class="editor-actions"><button class="btn btn-primary btn-sm" id="lesSaveBtn">Save lesson</button></div>
    </div>
    <form id="lessonForm" class="editor-grid">
      <div class="editor-main">
        <label class="fld"><span>Lesson title</span><input id="le_title" placeholder="e.g. Thinking in systems" required /></label>
        <label class="fld"><span>Lesson content</span></label>
        <textarea id="le_body"></textarea>
        <div class="side-card" id="quizBuilder" style="margin-top:18px">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:14px">
            <h3 style="margin:0">Quiz <span class="muted" style="font-weight:600">(optional — gates completion)</span></h3>
            <label class="muted" style="display:flex;align-items:center;gap:6px;font-size:13px">Pass %
              <input id="qz_pass" type="number" min="1" max="100" value="70" style="width:72px;padding:8px;border:1px solid var(--divider);border-radius:6px;background:var(--bg);color:var(--ink)" /></label>
          </div>
          <div id="qz_questions"></div>
          <button type="button" class="btn btn-outline btn-sm" id="qz_add">+ Add question</button>
        </div>
      </div>
      <aside class="editor-side">
        <div class="side-card">
          <h3>Lesson settings</h3>
          <label class="fld"><span>Slug</span><input id="le_slug" placeholder="auto-from-title" /></label>
          <label class="fld"><span>Video embed URL (optional)</span><input id="le_video" placeholder="https://www.youtube.com/embed/…" /></label>
          <label class="fld"><span>Duration (minutes)</span><input id="le_duration" type="number" min="0" value="0" /></label>
          <label class="fld checkbox"><input type="checkbox" id="le_preview" /> <span>Free preview (open to all)</span></label>
        </div>
      </aside>
    </form>
  </main>

  <!-- INBOX -->
  <main class="studio-main" id="inboxView" hidden>
    <div class="studio-head"><div><h1>Academy applications</h1><p class="muted">People applying to Academy courses, newest first.</p></div></div>
    <div class="inbox-list" id="inboxList"></div>
  </main>

  <!-- DIARY MODERATION (public journal submissions) -->
  <main class="studio-main" id="moderationView" hidden>
    <div class="studio-head"><div><h1>Diary moderation</h1><p class="muted">Everything waiting on a decision. Private and event entries are never shown here.</p></div></div>
    <h2 class="studio-sec-h">Member submissions</h2>
    <p class="muted">Public journal submissions from members. Approving publishes the entry to the Diary feed under the author’s name.</p>
    <div class="inbox-list" id="modList"></div>
    <h2 class="studio-sec-h">Reader comments <span class="badge draft" id="modCommentsBadge" hidden></span></h2>
    <p class="muted">Nothing a reader writes appears publicly until it is published here. A comment several readers have reported comes back to this list even after it was published.</p>
    <div class="inbox-list" id="modComments"></div>
  </main>

  <!-- MEMBERS — the member desk (lib/MemberRoster.php) -->
  <main class="studio-main" id="membersView" hidden>
    <div class="studio-head">
      <div><h1>Members</h1><p class="muted">Everybody who belongs to Afrovanguard: their record, their access, their card for the CACENTRE gate. Every change is checked before it is written, and recorded.</p></div>
      <div class="mem-head-ops">
        <button class="btn btn-outline" id="memCardsBtn" title="Give every active member with no card a secure card for the gate">Issue cards</button>
        <button class="btn btn-primary" id="memNewBtn">+ Add member</button>
      </div>
    </div>
    <div class="studio-subtabs" role="tablist" aria-label="Member sections">
      <button class="subtab active" data-mv="dash" role="tab">Dashboard</button>
      <button class="subtab" data-mv="roster" role="tab">Roster</button>
      <button class="subtab subtab-go" data-ngv-open="members" type="button">NextGen Vanguard <span aria-hidden="true">→</span></button>
      <button class="subtab" data-mv="roles" role="tab">Roles</button>
      <button class="subtab" data-mv="verify" role="tab">To verify <span class="badge draft" id="mvBadge" hidden></span></button>
      <button class="subtab" data-mv="centres" role="tab">Centres</button>
      <button class="subtab" data-mv="approvals" role="tab">Approvals <span class="badge draft" id="apprBadge" hidden></span></button>
      <button class="subtab" data-mv="import" role="tab">Import</button>
      <button class="subtab" data-mv="volunteers" role="tab">Volunteers</button>
      <button class="subtab" data-mv="dups" role="tab">Duplicates</button>
      <button class="subtab" data-mv="dues" role="tab">Dues</button>
      <button class="subtab" data-mv="offline" role="tab">Offline payments <span class="badge draft" id="offHeldBadge" hidden></span></button>
      <button class="subtab" data-mv="bdaypay" role="tab">Gift payouts <span class="badge draft" id="bdayPayBadge" hidden></span></button>
      <button class="subtab" data-mv="bdaywish" role="tab">Birthday wishes <span class="badge draft" id="bdayWishBadge" hidden></span></button>
      <button class="subtab" data-mv="profrev" role="tab">Profile changes <span class="badge draft" id="profRevBadge" hidden></span></button>
    </div>

    <div class="side-card mem-create" id="memCreate" hidden>
      <h3>Add a member</h3>
      <div class="mem-create-grid">
        <label class="fld"><span>Name</span><input id="mc_name" placeholder="Full name" autocomplete="off" /></label>
        <label class="fld"><span>Email</span><input id="mc_email" type="email" placeholder="name@example.com" autocomplete="off" /></label>
        <label class="fld"><span>Phone</span><input id="mc_phone" inputmode="tel" placeholder="0803 000 0000" /></label>
        <label class="fld"><span>Centre</span><select id="mc_centre" data-centre-pick><option value="">No centre</option></select></label>
        <label class="fld"><span>Access level</span><select id="mc_role"></select></label>
        <label class="fld"><span>Membership level</span><select id="mc_level"></select></label>
        <label class="fld"><span>Birthday</span><input id="mc_bday" placeholder="1998-07-14 or 07-14" maxlength="10" /></label>
        <label class="fld"><span>Joined</span><input id="mc_joined" type="date" /></label>
      </div>
      <div class="mem-errors" id="mc_errors" role="alert" hidden></div>
      <div class="editor-actions"><button class="btn btn-outline btn-sm" id="memCreateCancel">Don't create</button><button class="btn btn-primary btn-sm" id="memCreateSave">Create member</button></div>
      <p class="muted tiny">They get a secure card for the CACENTRE gate at once. They sign in with Google (an org email) or set a password from the link we email them.</p>
    </div>

    <section class="mem-pane" data-pane="dash">
      <!-- Each tile is a list: press it and the roster opens filtered to exactly what it counted. -->
      <div id="memTiles" aria-live="polite"></div>
      <div class="mem-counts" id="memCounts"></div>
      <div class="mem-dash">
        <div class="side-card"><h3>Joined, month by month</h3><div class="mem-bars" id="memJoined"></div></div>
        <div class="side-card"><h3>What needs fixing</h3><div id="memQuality"></div></div>
        <div class="side-card"><h3>By centre</h3><div id="memCentres"></div></div>
      </div>
      <div class="side-card" id="memIntake" hidden>
        <h3>Promoted from NGG, waiting for an email</h3>
        <p class="muted tiny">NGG promoted these members to NextGen Vanguard, but has no usable email for them, so they have no account here yet. Type the address and the account, the NGV enrolment and the NGV ID are made at once.</p>
        <div id="memIntakeList"></div>
      </div>
      <h2 class="mem-audit-h">Recent activity</h2>
      <div class="inbox-list" id="memAudit"></div>
    </section>

    <section class="mem-pane" data-pane="roster" hidden>
      <div class="mem-filters">
        <div class="search-wrap mem-search">&#128269;<input type="search" id="memQ" placeholder="Search name, email or phone…" aria-label="Search members" /></div>
        <select id="memRole" aria-label="Filter by access level"><option value="">All access levels</option></select>
        <select id="memStatus" aria-label="Filter by status"><option value="">All statuses</option><option value="active">Active</option><option value="suspended">Suspended</option></select>
        <select id="memKind" aria-label="Which accounts"><option value="">Afrovanguard members</option><option value="ngv">NextGen Vanguards</option><option value="member">Members who are not NGV</option><option value="learner">Academy learners (not members)</option><option value="all">Every account</option></select>
        <select id="memWorkRole" aria-label="Filter by work role"><option value="">Any work role</option></select>
        <select id="memCentre" aria-label="Filter by centre"><option value="">Any centre</option></select>
        <select id="memLevel" aria-label="Filter by level"><option value="">Any level</option></select>
        <select id="memVolunteer" aria-label="Volunteers"><option value="">Volunteers or not</option><option value="yes">Volunteers</option><option value="no">Not volunteers</option></select>
        <select id="memMissing" aria-label="Members with something missing"><option value="">Complete or not</option><option value="phone">No phone</option><option value="birthday">No birthday</option><option value="card">No gate card</option></select>
        <select id="memSegment" aria-label="Dashboard list"><option value="">Any record</option></select>
        <select id="memMembership" aria-label="Filter by dues"><option value="">Any dues</option><option value="member">Paying dues</option><option value="lifetime">Lifetime dues</option><option value="current">Dues paid</option><option value="due_soon">Dues due within 30 days</option><option value="lapsed">Dues lapsed</option><option value="cancelled">Dues ended by the office</option><option value="never">Never paid dues</option><option value="owing">Behind on dues</option><option value="obliged">Owe dues (behind or not)</option></select>
        <select id="memSort" aria-label="Order"><option value="">Newest first</option><option value="name">Name A–Z</option><option value="centre">Centre</option><option value="role">Access level</option></select>
      </div>
      <div class="mem-chips-bar" id="memChips" aria-live="polite"></div>
      <div class="mem-tools"><a class="btn btn-outline btn-sm" id="memExport" href="#" download>Export these as CSV</a></div>
      <!-- Many at once: one declared action, per-row verdicts, capped at 500 -->
      <div class="mem-bulk" id="memBulk" hidden role="region" aria-label="Act on the chosen members">
        <span id="memBulkCount" aria-live="polite"></span>
        <button class="btn btn-outline btn-sm" id="memBulkAll" hidden></button>
        <select id="memBulkAction" aria-label="Action for the chosen members">
          <option value="">Choose an action…</option>
        </select>
        <select id="memBulkRole" hidden aria-label="Work role"></select>
        <input id="memBulkValue" hidden aria-label="Value for the action" />
        <select id="memBulkProject" hidden aria-label="Expression or programme they volunteer on"></select>
        <select id="memBulkType" hidden aria-label="What they volunteer as"></select>
        <button class="btn btn-primary btn-sm" id="memBulkGo" disabled>Apply</button>
        <button class="btn btn-outline btn-sm" id="memBulkClear">Clear selection</button>
        <a class="btn btn-outline btn-sm" id="memBulkExport" href="#" download>Export chosen</a>
        <button class="btn btn-outline btn-sm" id="memBulkMsg" aria-expanded="false" aria-controls="memMsgForm">Message chosen…</button>
      </div>
      <div id="memBulkResult" role="status"></div>
      <form class="mem-msg" id="memMsgForm" hidden autocomplete="off">
        <h3 class="mem-card-h">A message to the chosen members</h3>
        <label class="fld"><span>Title</span><input id="msgTitle" maxlength="160" required /></label>
        <label class="fld"><span>Message</span><textarea id="msgBody" rows="4" maxlength="2000" required></textarea></label>
        <label class="mem-msg-mail"><input type="checkbox" id="msgEmail" /> Email it too, not only a notification in their portal</label>
        <p class="muted tiny">Suspended accounts are skipped. At most 500 members; the send is recorded in the audit log.</p>
        <div class="editor-actions"><button type="button" class="btn btn-outline btn-sm" id="msgCancel">Don't send</button><button type="submit" class="btn btn-primary btn-sm" id="msgSend">Send message</button></div>
      </form>
      <label class="mem-check mem-selpage"><input type="checkbox" id="memSelPage" /> <span>Select this page</span></label>
      <div class="entry-list" id="memList"></div>
      <div class="mem-pager" id="memPager"></div>
    </section>

    <section class="mem-pane" data-pane="import" hidden>
      <div class="side-card">
        <h3>Import members from a spreadsheet</h3>
        <p class="muted">Save the sheet as CSV. The first row names the columns: <b>Name</b> and <b>Email</b> (both required), Phone, Centre, Access level, Level, Date of birth, Date joined, <b>NGV number</b> (the number on a card they already hold), Card code (an older card read by a format below). An email that already has an account <b>is</b> that account: the row fills it in and links it — and any NGV application under the same email — rather than making a second. Importing twice updates the same people.</p>
        <label class="btn btn-outline btn-sm mem-file">Choose CSV…<input type="file" id="miFile" accept=".csv,text/csv" hidden /></label>
        <span class="muted tiny" id="miFileName"></span>
        <div class="mem-create-grid mem-gap-top">
          <label class="fld"><span>What the ID column holds</span><select id="miIdFormat" aria-describedby="miIdHelp"></select></label>
          <label class="fld"><span>Cards these members already hold</span><select id="miFormat"></select></label>
          <label class="fld mem-check"><input type="checkbox" id="miOverwrite" /> <span>Replace values a record already has (default: fill blanks only)</span></label>
        </div>
        <p class="muted tiny" id="miIdHelp">If your cards carry your own member ID (and their QR encodes it), define its format once from one example. IDs that fit it are imported and the gate reads those cards; IDs that do not fit are named in the check.</p>
        <div class="side-card mem-format" id="miNewIdFormat" hidden>
          <label class="fld"><span>One member ID, exactly as printed</span><input id="ifExample" placeholder="AVG/23/0042" maxlength="40" /></label>
          <label class="fld"><span>A name for these IDs</span><input id="ifLabel" placeholder="Afrovanguard member IDs" maxlength="60" /></label>
          <label class="fld"><span>Shape (optional): 9 a digit, A a letter, X either</span><input id="ifMask" placeholder="worked out from the example" maxlength="40" /></label>
          <div class="mem-errors" id="ifErrors" role="alert" hidden></div>
          <div class="editor-actions"><button class="btn btn-outline btn-sm" id="ifCancel">Keep the current format</button><button class="btn btn-primary btn-sm" id="ifSave">Save ID format</button></div>
        </div>
        <div class="side-card mem-format" id="miNewFormat" hidden>
          <label class="fld"><span>What one of the old cards scans as</span><input id="mfExample" placeholder="https://old.example.org/member/00042" /></label>
          <label class="fld"><span>The member's number in it</span><input id="mfNumber" placeholder="00042" /></label>
          <label class="fld"><span>A name for these cards</span><input id="mfLabel" placeholder="2023 laminated cards" /></label>
          <p class="muted tiny" id="mfDerived"></p>
          <div class="editor-actions"><button class="btn btn-outline btn-sm" id="mfCancel">Keep the current format</button><button class="btn btn-outline btn-sm" id="mfDerive">Work out the format</button><button class="btn btn-primary btn-sm" id="mfSave" hidden>Save format</button></div>
        </div>
        <div class="mem-try" id="miTry" hidden><input id="miTryText" placeholder="Try a card: scan or paste one" aria-label="Try a card against this format" /><button class="btn btn-outline btn-sm" id="miTryBtn">Try</button><span class="tiny" id="miTryRes"></span></div>
        <div class="editor-actions"><button class="btn btn-outline btn-sm" id="miCheck" disabled>Check what would change</button><button class="btn btn-primary btn-sm" id="miApply" hidden>Import</button></div>
        <div id="miResult"></div>
        <div id="miRuns" aria-live="polite"></div>
      </div>
    </section>

    <!-- Dues: who owes them, what they cost, and who is behind (lib/Membership.php) -->
    <section class="mem-pane" data-pane="dues" hidden>
      <div class="mem-dash">
        <div class="side-card">
          <h3>The rules</h3>
          <p class="muted tiny">Every member at or above the level below owes dues each month, from the later of the start date and the day they joined. NextGen Vanguards are not charged here: their membership is on the NGV account. A payment covers the oldest month owed first.</p>
          <form class="dues-rules" id="duesRules" autocomplete="off" novalidate>
            <label class="mem-check"><input type="checkbox" id="dr_enabled"> <span>Members owe dues</span></label>
            <label class="fld"><span>A month (₦)</span><input id="dr_monthly" inputmode="numeric" maxlength="8"></label>
            <label class="fld"><span>A year (₦)</span><input id="dr_annual" inputmode="numeric" maxlength="8"></label>
            <label class="fld"><span>Owed from</span><input id="dr_start" type="date"></label>
            <label class="fld"><span>Owed from level</span><select id="dr_level"></select></label>
            <div class="mem-errors" id="dr_errors" role="alert" hidden></div>
            <p class="muted tiny" id="dr_note"></p>
            <div class="editor-actions"><button type="submit" class="btn btn-primary btn-sm" id="dr_save">Save the rules</button></div>
          </form>
        </div>
        <div class="side-card">
          <h3>Academy membership</h3>
          <p class="muted tiny">What it costs to unlock every members’ programme for a year. Separate from member dues. In the wording you can use {min_usd}, {min_ngn}, {rate} and {price_ngn}; leave it blank for the standard words.</p>
          <form class="dues-rules" id="acmRules" autocomplete="off" novalidate>
            <label class="fld"><span>Membership is</span><select id="acm_mode"><option value="donation">A donation, from a minimum</option><option value="fixed">A fixed price</option></select></label>
            <label class="fld" data-acm="donation"><span>Minimum donation ($ a year)</span><input id="acm_min" inputmode="numeric" maxlength="5"></label>
            <label class="fld" data-acm="donation"><span>Naira to one dollar</span><input id="acm_rate" inputmode="numeric" maxlength="6"></label>
            <label class="fld" data-acm="fixed"><span>Price (₦ a year)</span><input id="acm_fixed" inputmode="numeric" maxlength="8"></label>
            <label class="fld"><span>Headline (optional)</span><input id="acm_headline" maxlength="300" placeholder="From ${min_usd} / yr"></label>
            <label class="fld"><span>Note under it (optional)</span><input id="acm_note" maxlength="300"></label>
            <p class="muted tiny" id="acm_preview" aria-live="polite"></p>
            <div class="mem-errors" id="acm_errors" role="alert" hidden></div>
            <div class="editor-actions"><button type="submit" class="btn btn-primary btn-sm" id="acm_save">Save membership terms</button></div>
          </form>
        </div>
        <div class="side-card">
          <h3>Behind on dues</h3>
          <div class="ov-grid mem-tiles" id="duesTotals" aria-live="polite"></div>
          <div class="mem-tools"><button class="btn btn-outline btn-sm" id="duesOpenRoster">Open them in the roster</button></div>
        </div>
      </div>
      <h2 class="mem-audit-h">Largest debts first</h2>
      <div class="entry-list" id="duesOwing" aria-live="polite"></div>
    </section>

    <section class="mem-pane" data-pane="bdaypay" hidden>
      <p class="muted">Birthday gift money members asked to withdraw (ADR 0093). Pay it by bank transfer from the Afrovanguard account. Two people: one approves, a different one records the transfer reference. Nobody decides their own.</p>
      <div class="mem-filters"><select id="bdayPayStatus" aria-label="Which payouts"><option value="open">Waiting</option><option value="paid">Paid</option><option value="rejected">Not paid</option><option value="all">All</option></select></div>
      <div class="entry-list" id="bdayPayList" aria-live="polite"></div>
    </section>
    <section class="mem-pane" data-pane="bdaywish" hidden>
      <p class="muted">Birthday wishes members send each other in the portal. The AI (Groq first) checks each one as it is sent: a kind wish reaches the member at once, an unkind one, or one with a link or phone number, is declined and never shown (ADR 0109). Only while the AI cannot answer does a wish wait; the cron asks again, and you may pass it on or decline it yourself. Nobody decides a wish they sent or one sent to them.</p>
      <div class="mem-filters"><select id="bdayWishStatus" aria-label="Which wishes"><option value="all">All</option><option value="held">Waiting for the AI</option><option value="released">Passed on</option><option value="declined">Declined</option></select></div>
      <div class="entry-list" id="bdayWishList" aria-live="polite"></div>
    </section>
    <section class="mem-pane" data-pane="profrev" hidden>
      <p class="muted">Changes members make to their own profile. The AI reads a new name, place or "About you" before it is saved (ADR 0146). A fine change is saved at once and a rude, fake or advertising one is declined with a reason. A new name that looks like another person waits here for you, and so does any change while the AI cannot answer (the cron asks it again). Phone numbers and emergency contacts are never shown here. Nobody decides their own.</p>
      <div class="mem-filters"><select id="profRevStatus" aria-label="Which changes"><option value="held">Waiting</option><option value="applied">Saved</option><option value="declined">Declined</option><option value="all">All</option></select></div>
      <div class="entry-list" id="profRevList" aria-live="polite"></div>
    </section>
    <section class="mem-pane" data-pane="offline" hidden>
      <p class="muted">Money paid by transfer, cash, POS or deposit. Nothing is credited on anybody’s word: the receipt is read (Gemini vision) and checked — the amount, the date, that it went to Afrovanguard, that it has not been used before — and credited only if every check passes. A payment that fails is held, with the reasons.</p>
      <p class="muted tiny" id="offReader"></p>
      <div class="mem-filters"><select id="offStatus" aria-label="Which payments"><option value="">All</option><option value="checked">Checked — confirm the money arrived</option><option value="held">Held — not credited</option><option value="verified">Confirmed and credited</option><option value="rejected">Rejected</option></select></div>
      <div class="entry-list" id="offList" aria-live="polite"></div>
      <div class="side-card" id="offExBox">
        <h3>Offline exceptions</h3>
        <p class="muted tiny">Payments are made through Paystack. Offline is for a member who cannot pay online: a Super Admin opens it for them, for dues or the NGV account, with a reason they are shown. It lasts 30 days and closes when a payment under it is credited. Another admin confirms the money.</p>
        <div class="mem-create-grid" id="offExForm" hidden>
          <label>Member email<input id="offExEmail" type="email" autocomplete="off"></label>
          <label>For<select id="offExPurpose"><option value="dues">Membership dues</option><option value="ngv">NGV account</option></select></label>
          <label>Why they cannot pay through Paystack<input id="offExReason" maxlength="500"></label>
          <button type="button" class="btn btn-primary btn-sm" id="offExGrant">Open offline payment</button>
        </div>
        <div class="entry-list" id="offExList" aria-live="polite"></div>
      </div>
    </section>

    <!-- Volunteers by project (lib/VolunteerProjects.php) -->
    <section class="mem-pane" data-pane="volunteers" hidden>
      <p class="muted">Volunteers serve an expression or programme, as a type — a mentor on one, the media volunteer on another. Make members volunteers from the <b>Roster</b> (one, chosen, or every match) or on a member's record. NGG's volunteers are placed by NGG and appear on Next Generation Genius on their own.</p>
      <div class="vp-grid" id="vpList"><p class="muted">Loading…</p></div>
      <div class="side-card vp-new">
        <h3>Add a programme</h3>
        <div class="mem-create-grid">
          <label class="fld"><span>Name</span><input id="vpName" maxlength="120" placeholder="e.g. Community Health Drive" /></label>
          <label class="fld"><span>What it is (optional)</span><input id="vpBlurb" maxlength="300" /></label>
        </div>
        <button class="btn btn-primary btn-sm" id="vpAdd">Add programme</button>
      </div>
      <div id="vpMembers" class="side-card" hidden></div>
      <!-- NGG volunteers seeded from a file (lib/VolunteerSeeds.php) -->
      <div class="side-card vs-seed" id="vsSeed">
        <h3>Seed NGG volunteers from a file</h3>
        <p class="muted tiny">NGG’s volunteer export as CSV (volunteerId, name, email, phone, role, programme, centre, faculty, courses, safeguarding, status). Nobody gets an account made for them: each volunteer is linked the moment they sign in to Afrovanguard with that email, and opens their Volunteer dashboard. Anybody who already has an account is linked when you apply.</p>
        <p class="muted tiny" id="vsStatus" aria-live="polite"></p>
        <div class="editor-actions"><label class="btn btn-outline btn-sm" for="vsFile">Choose CSV…</label><input type="file" id="vsFile" accept=".csv,text/csv" class="sr-only" /><span class="muted tiny" id="vsFileName"></span></div>
        <div class="editor-actions"><button class="btn btn-outline btn-sm" id="vsCheck" disabled>Check what would change</button><button class="btn btn-primary btn-sm" id="vsApply" hidden>Seed</button></div>
        <div id="vsResult" aria-live="polite"></div>
      </div>
    </section>

    <section class="mem-pane" data-pane="roles" hidden>
      <p class="muted">The work roles members hold, one list. Say what each covers: task matching reads the description as well as the name, so a task about a flyer finds the people whose role covers design. Renaming a role renames it on everybody who holds it.</p>
      <form class="mem-role-new" id="roleNew" autocomplete="off">
        <label class="fld"><span>New role</span><input id="roleNewName" maxlength="40" placeholder="Media" required /></label>
        <label class="fld mem-role-desc"><span>What it covers</span><input id="roleNewDesc" maxlength="500" placeholder="Photos, video, posters and the socials" /></label>
        <button class="btn btn-primary btn-sm" type="submit">Add role</button>
      </form>
      <p class="muted tiny" id="roleMsg" role="status" aria-live="polite"></p>
      <div id="memRolesList"><p class="muted">Loading…</p></div>
    </section>

    <section class="mem-pane" data-pane="verify" hidden>
      <p class="muted">Being a member is something somebody at the office DID, with a record of who, when and on what basis. An <code id="mvDomain">afrovanguard.org.ng</code> address used to be enough on its own, so anybody the organisation had ever given an address to was a member for ever and “who made this person a member?” had no answer.</p>
      <p class="muted tiny">Nobody was locked out when this changed: everybody the old rule covered is <b>grandfathered</b> — they keep their access, and they are on this list until somebody decides. From here you can <b>verify</b> them (they are a member, and you say what that rests on), or record that they are <b>not a member</b>, which beats their role and their address. Taking a verification back is not a suspension: it says nobody has established who they are, and their standing falls back to their access level.</p>
      <p class="muted tiny">The address still decides whether a sign-in code is required, which Google Workspace account somebody has and how the community segments its spaces. None of that is membership, and none of it changed.</p>
      <p class="muted tiny" id="mvMsg" role="status" aria-live="polite"></p>
      <div id="memVerifyList" aria-live="polite"><p class="muted">Loading…</p></div>
    </section>

    <section class="mem-pane" data-pane="approvals" hidden>
      <p class="muted">An admin's acts that take somebody's access away — suspending members, or ending dues for several at once — wait here for a second person, as NGG's do. A Super Admin or another admin approves or rejects them; nobody decides their own. Approved, the request runs exactly as it was asked, as the person who asked. A request nobody decides in 14 days expires.</p>
      <label class="fld appr-filter"><span>Show</span><select id="apprStatus"><option value="pending">Waiting</option><option value="approved">Approved</option><option value="rejected">Not approved</option><option value="failed">Could not run</option><option value="withdrawn">Withdrawn</option><option value="expired">Expired</option><option value="all">Everything</option></select></label>
      <h3 class="appr-h3">From members</h3>
      <p class="muted tiny">What members ask for from their own portal → Membership: another centre, corrected details, pausing or leaving. Approved, a change of centre or details is applied to their record at once; anything else is answered, and you act on it.</p>
      <div id="mreqList" aria-live="polite"><p class="muted">Loading…</p></div>
      <h3 class="appr-h3">Roles, projects and ideas from joining</h3>
      <p class="muted tiny">What members chose when they joined, or later under My growth. Confirming a role appoints them to it; confirming a project places them on it for the session. Declining needs a reason, which the member sees. Nobody decides their own.</p>
      <div id="pickList" aria-live="polite"><p class="muted">Loading…</p></div>
      <h3 class="appr-h3">From admins</h3>
      <div id="apprList" aria-live="polite"><p class="muted">Loading…</p></div>
    </section>

    <section class="mem-pane" data-pane="centres" hidden>
      <p class="muted">The centres members belong to, one list with a short code, as NGG keeps its centres. A member's centre is one of these or none. Renaming a centre renames it on every member there; a centre in use is retired, not deleted — its members keep it, and nobody new is put there.</p>
      <p class="mem-cac-note" id="centreCacNote" role="status" hidden><b>Centres come from CACENTRE.</b> Its locations list is the only list of places: a location added, renamed or taken off in CACENTRE → Attendance → Desks and settings → Locations is added, renamed (with its members) or retired here within minutes, and each centre's days and terms decide when its members are expected. The code is still set here. <span id="centreCacWhen"></span></p>
      <form class="mem-centre-new" id="centreNew" autocomplete="off">
        <label class="fld"><span>New centre</span><input id="centreNewName" maxlength="60" placeholder="Egbeda" required /></label>
        <label class="fld"><span>Code</span><input id="centreNewCode" class="mem-centre-code" maxlength="8" placeholder="EG" aria-describedby="centreCodeHelp" /></label>
        <button class="btn btn-primary btn-sm" type="submit">Add centre</button>
      </form>
      <p class="muted tiny" id="centreCodeHelp">Leave the code blank and one is made from the name.</p>
      <p class="muted tiny" id="centreMsg" role="status" aria-live="polite"></p>
      <div id="memCentresList"><p class="muted">Loading…</p></div>
    </section>

    <section class="mem-pane" data-pane="dups" hidden>
      <p class="muted">Records that look like one person — the same name, or the same phone. Shown, never merged: a person decides.</p>
      <div id="memDups"></div>
    </section>
  </main>

  <!-- One member, the whole record -->
  <div class="modal-backdrop" id="memDrawer" hidden>
    <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="mdTitle">
      <div class="modal-top"><h2 id="mdTitle">Member</h2><button class="btn btn-outline btn-sm" id="mdClose" aria-label="Close">✕</button></div>
      <div class="modal-body">
        <section class="mem-eval" id="mdEval" aria-labelledby="mdEvalH" aria-live="polite"><h3 class="mem-card-h" id="mdEvalH">How they are doing</h3><p class="muted">…</p></section>
        <section class="mem-eval mem-eval-ngv" id="mdNgv" aria-labelledby="mdNgvH" hidden></section>
        <section class="mem-eval lrn-roster-sum" id="mdAcademy" aria-label="Academy" hidden></section>
        <h3 class="mem-card-h">Details</h3>
        <div class="mem-create-grid">
          <label class="fld"><span>Name</span><input id="md_name" /></label>
          <label class="fld"><span>Email</span><input id="md_email" type="email" /></label>
          <label class="fld"><span>Phone</span><input id="md_phone" inputmode="tel" /></label>
          <label class="fld"><span>Centre</span><select id="md_centre" data-centre-pick><option value="">No centre</option></select></label>
          <label class="fld"><span>Access level</span><select id="md_role"></select></label>
          <label class="fld"><span>Membership level</span><select id="md_level"></select></label>
          <label class="fld"><span>Birthday</span><input id="md_bday" maxlength="10" placeholder="1998-07-14 or 07-14" /></label>
          <label class="fld"><span>Joined</span><input id="md_joined" type="date" /></label>
        </div>
        <label class="fld"><span>Work roles</span><input id="md_work_roles" maxlength="300" placeholder="Media, Events, Instructor" aria-describedby="md_work_roles_h" /></label>
        <div class="mem-role-chips" id="md_role_chips" role="group" aria-label="Work roles on the list — press to give or take away"></div>
        <p class="muted tiny" id="md_work_roles_h">As many as they do — press a role, or type one, separated by commas; a new one joins the list under Roles. Tasks go to whoever’s roles and description fit.</p>
        <label class="fld"><span>What they do</span><textarea id="md_about" rows="3" maxlength="<?= Bio::MAX ?>" data-bio placeholder="Runs the Egbeda Saturday class; good with video editing."></textarea></label>
        <h3 class="mem-card-h">Activity</h3>
        <div class="mem-activity" id="mdActivity" aria-live="polite"><span class="muted">…</span></div>
        <h3 class="mem-card-h">Notes</h3>
        <form class="mem-note-add" id="mdNoteForm" autocomplete="off">
          <label class="fld"><span>Add a note — dated and signed</span><textarea id="mdNoteBody" rows="2" maxlength="2000" placeholder="Called about dues; will pay Friday."></textarea></label>
          <button type="submit" class="btn btn-outline btn-sm">Add note</button>
        </form>
        <div class="mem-notes" id="mdNotes"></div>
        <label class="fld"><span>Older notes (one box)</span><textarea id="md_notes" rows="2"></textarea></label>
        <div class="mem-errors" id="md_errors" role="alert" hidden></div>
        <p class="muted tiny" id="md_lock" hidden></p>
        <h3 class="mem-card-h">Volunteer</h3>
        <div id="mdVol" aria-live="polite"><span class="muted">…</span></div>
        <div class="mem-card-row vp-add">
          <select id="mdVolProject" aria-label="Expression or programme"></select>
          <select id="mdVolType" aria-label="Volunteers as"></select>
          <button class="btn btn-outline btn-sm" id="mdVolAdd">Place as volunteer</button>
        </div>
        <h3 class="mem-card-h">Dues</h3>
        <p class="muted tiny">Dues open paid courses. They are not Afrovanguard membership: paying them changes nobody's access level.</p>
        <div id="mdMembership" aria-live="polite"></div>
        <div class="mem-ms-form" id="mdMsForm" hidden>
          <div class="mem-create-grid">
            <label class="fld"><span>Months</span><input id="ms_months" type="number" min="1" max="120" value="12" /></label>
            <label class="fld"><span>Amount paid (₦) — 0 if none</span><input id="ms_amount" type="number" min="0" value="0" /></label>
            <label class="fld"><span>Day paid</span><input id="ms_paid_on" type="date" /></label>
            <label class="fld"><span>Receipt — required when money was paid</span><input id="ms_evidence" type="file" accept="image/*,application/pdf" /></label>
            <label class="fld"><span>How it was paid</span><select id="ms_method"><option value="">— no payment —</option></select></label>
            <label class="fld"><span>Receipt or reference</span><input id="ms_ref" maxlength="60" /></label>
          </div>
          <label class="fld"><span>Reason or note</span><input id="ms_note" maxlength="500" placeholder="Required when nothing was paid, unless it is a waiver" /></label>
          <p class="muted tiny">Money is credited once the receipt is checked. Months with nothing paid are a waiver or need a reason, and are recorded at once.</p>
          <div class="editor-actions"><button class="btn btn-outline btn-sm" id="msCancelForm">Don't record</button><button class="btn btn-primary btn-sm" id="msSave">Record</button></div>
        </div>
        <div class="editor-actions" id="mdMsActions">
          <button class="btn btn-outline btn-sm" id="msGrant">Record dues / give months</button>
          <button class="btn btn-outline btn-sm" id="msLifetime">Lifetime dues</button>
          <button class="btn btn-outline btn-sm" id="msEnd">End dues</button>
          <button class="btn btn-outline btn-sm" id="msReinstate" hidden>Undo the ending</button>
        </div>
        <details class="mem-history"><summary>Dues history</summary><div id="mdMsHistory"></div></details>
        <h3 class="mem-card-h">Cards at the gate</h3>
        <div id="mdCards"></div>
        <div class="editor-actions">
          <a class="btn btn-primary btn-sm" id="mdPrint" href="#" target="_blank" rel="noopener">Print card</a>
          <button class="btn btn-outline btn-sm" id="mdReissue">Lost card — issue a new one</button>
          <button class="btn btn-outline btn-sm" id="mdRetire" hidden>Reprinted — retire the old card</button>
        </div>
        <h3 class="mem-card-h">On the printed card</h3>
        <div class="mem-cardphoto" id="mdCardPhoto">
          <div class="mem-cp-frame"><img id="mdCpImg" alt="Card photo" hidden><span id="mdCpNone">No photo — the card prints initials.</span></div>
          <div class="mem-cp-side">
            <div class="editor-actions is-inline">
              <button class="btn btn-outline btn-sm" id="mdCpPick" type="button">Add photo</button>
              <button class="btn btn-outline btn-sm" id="mdCpClear" type="button" hidden>Remove photo</button>
            </div>
            <input type="file" id="mdCpFile" accept="image/jpeg,image/png,image/webp" hidden>
            <label class="mem-cp-role">Title under the name <input id="md_cardrole" maxlength="40" placeholder="e.g. Chief Servant"></label>
            <button class="btn btn-outline btn-sm" id="mdRoleSave" type="button">Save title</button>
            <p class="mem-cp-msg" id="mdCpMsg" role="status" aria-live="polite"></p>
          </div>
        </div>
        <h3 class="mem-card-h" id="mdOnsiteH">Work at CACENTRE</h3>
        <div class="mem-onsite" role="group" aria-labelledby="mdOnsiteH">
          <p class="muted tiny" id="mdOnsiteNow" aria-live="polite"></p>
          <label>On site <select id="md_onsite">
            <option value="auto">The gate decides</option>
            <option value="on">On site at CACENTRE</option>
            <option value="off">Not on site</option>
          </select></label>
          <label>Why (optional) <input id="md_onsite_note" maxlength="300" placeholder="e.g. Front desk, Monday to Friday"></label>
          <button class="btn btn-outline btn-sm" id="mdOnsiteSave" type="button">Save on-site status</button>
          <p class="muted tiny">Only people on site get CACENTRE tasks, its week and its Goalspace. Everyone else gets Afrovanguard tasks only.</p>
        </div>
        <details class="mem-history"><summary>What has happened to this member</summary><div id="mdTimeline"></div></details>
      </div>
      <div class="modal-foot"><button class="btn btn-outline btn-sm" id="mdSuspend"></button><button class="btn btn-primary btn-sm" id="mdSave">Save member</button></div>
    </div>
  </div>

  <!-- PEOPLE LIST -->
  <main class="studio-main" id="peopleView" hidden>
    <div class="studio-head">
      <div><h1>Team directory</h1><p class="muted">Leadership, team &amp; volunteers shown on the About page and directory. Set the Volunteer of the Month and birthdays here.</p></div>
      <button class="btn btn-primary" id="newPersonBtn">+ Add person</button>
    </div>
    <div class="ppl-tools" role="search">
      <label class="fld ppl-q"><span class="sr-only">Find a person</span><input type="search" id="pplQ" placeholder="Find by name, role, office or group" autocomplete="off" /></label>
      <div class="ppl-chips" role="group" aria-label="Show">
        <button type="button" class="ppl-chip is-on" data-pf="all" aria-pressed="true">All <b data-pc="all"></b></button>
        <button type="button" class="ppl-chip" data-pf="shown" aria-pressed="false">On the page <b data-pc="shown"></b></button>
        <button type="button" class="ppl-chip" data-pf="hidden" aria-pressed="false">Hidden <b data-pc="hidden"></b></button>
        <button type="button" class="ppl-chip" data-pf="nophoto" aria-pressed="false">No photo (initials only) <b data-pc="nophoto"></b></button>
        <button type="button" class="ppl-chip" data-pf="nobio" aria-pressed="false">No bio <b data-pc="nobio"></b></button>
        <button type="button" class="ppl-chip" data-pf="unlinked" aria-pressed="false">Not linked to an account <b data-pc="unlinked"></b></button>
        <button type="button" class="ppl-chip" data-pf="face" aria-pressed="false">Recognised in photos <b data-pc="face"></b></button>
      </div>
      <p class="muted ppl-count" id="pplCount" role="status" aria-live="polite"></p>
      <button type="button" class="btn btn-outline btn-sm" id="pplCardPhotos" title="Linked members who have a card photo but show initials on the People page">Use card photos</button>
    </div>
    <input type="file" id="pplPhotoFile" accept="image/jpeg,image/png,image/webp" hidden />
    <div class="entry-list" id="peopleList"></div>
  </main>

  <!-- PERSON EDITOR -->
  <main class="studio-main" id="personEditView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="pBackBtn">← All people</button>
      <div class="editor-actions">
        <button class="btn btn-outline btn-sm" id="pDeleteBtn" hidden>Delete</button>
        <button class="btn btn-primary btn-sm" id="pSaveBtn">Save person</button>
      </div>
    </div>
    <form id="personForm" class="editor-grid">
      <div class="editor-main">
        <label class="fld"><span>Full name</span><input id="p_name" placeholder="e.g. Omolola Adefuye" required /></label>
        <label class="fld"><span>Role / title</span><input id="p_role" placeholder="e.g. Volunteer, STS" /></label>
        <label class="fld"><span>Tagline (short line on the card)</span><input id="p_tagline" placeholder="e.g. A heart for people. A force for good." /></label>
        <label class="fld"><span>Bio</span><textarea id="p_bio" rows="5" maxlength="<?= Bio::MAX ?>" data-bio placeholder="Short biography shown on the profile."></textarea></label>
        <label class="fld"><span>Location</span><input id="p_location" placeholder="e.g. Lagos, Nigeria" /></label>
        <label class="fld"><span>Profession <strong class="badge published">Important</strong></span><input id="p_profession" maxlength="120" placeholder="e.g. Civil engineer" /></label>
      </div>
      <aside class="editor-side">
        <div class="side-card">
          <h3>Placement</h3>
          <label class="fld"><span>Tier (legacy)</span><select id="p_tier">
            <option value="management">Management</option><option value="director">Director</option>
            <option value="patron">Patron</option><option value="ngv">NGV</option>
            <option value="ngg">NGG</option><option value="volunteer">Volunteer</option></select></label>
<?php require_once dirname(__DIR__) . '/lib/people.php'; /* AV_TEAM_STRUCTURE: the one map of bodies and offices */ ?>
          <label class="fld"><span>Body (Constitution)</span><select id="p_body">
            <option value="">Not placed — worked out from tier and role</option>
<?php foreach (AV_TEAM_STRUCTURE as $avG): ?>            <optgroup label="<?= htmlspecialchars($avG['label'], ENT_QUOTES) ?>">
<?php foreach ($avG['bodies'] as $avBk => $avB): ?>              <option value="<?= htmlspecialchars($avBk, ENT_QUOTES) ?>"><?= htmlspecialchars($avB['label'], ENT_QUOTES) ?></option>
<?php endforeach; ?>            </optgroup>
<?php endforeach; ?>          </select></label>
          <label class="fld"><span>Office</span><select id="p_office">
            <option value="">— None / other —</option>
<?php foreach (av_team_bodies() as $avBk => $avB): ?>            <optgroup label="<?= htmlspecialchars($avB['def']['label'], ENT_QUOTES) ?>" data-body="<?= htmlspecialchars($avBk, ENT_QUOTES) ?>">
<?php foreach ($avB['def']['offices'] as $avOk => $avO): ?>              <option value="<?= htmlspecialchars($avOk, ENT_QUOTES) ?>"><?= htmlspecialchars($avO, ENT_QUOTES) ?></option>
<?php endforeach; ?>            </optgroup>
<?php endforeach; ?>          </select>
            <span class="muted" style="font-size:12px">Places the person on the People page, in constitutional order. Leave blank to keep the old tier.</span></label>
          <label class="fld"><span>Group</span><input id="p_grp" list="p_grp_list" placeholder="e.g. Media, Programmes, Alimosho chapter" />
            <datalist id="p_grp_list"></datalist>
            <span class="muted" style="font-size:12px">A free-form group for the People directory filter. Members from @afrovanguard.org.ng are auto-added; group them here.</span></label>
          <label class="fld checkbox"><input type="checkbox" id="p_featured" /> <span>Feature in Leadership spotlight</span></label>
          <label class="fld checkbox"><input type="checkbox" id="p_operations" /> <span>Operations team</span></label>
          <label class="fld"><span>Sort order</span><input id="p_position" type="number" value="0" /></label>
        </div>
        <div class="side-card" id="pVisCard" hidden>
          <h3>Visibility</h3>
          <p class="muted" id="pVisState" role="status"></p>
          <label class="fld" id="pVisReasonFld"><span>Why hide it (the member is told)</span><input id="pVisReason" maxlength="300" placeholder="e.g. They asked to step back for now" /></label>
          <button type="button" class="btn btn-outline btn-sm" id="pVisBtn">Hide profile</button>
        </div>
        <div class="side-card" id="pPicsCard" hidden>
          <h3>Their pictures</h3>
          <p class="muted">Pictures the member added to their profile. Take one down if it is not suitable: give a reason, and they are told.</p>
          <ul class="pd-pics" id="pPics"></ul>
        </div>
        <div class="side-card" id="pAcctCard" hidden>
          <h3>Member account</h3>
          <p class="muted" id="pAcctState" role="status"></p>
          <div id="pAcctLink" hidden>
            <div id="pAcctSuggest"></div>
            <label class="fld"><span>Find their account by name or email</span><input type="search" id="pAcctQ" placeholder="e.g. Ada or ada@" autocomplete="off" /></label>
            <ul class="pacct-list" id="pAcctResults" aria-live="polite"></ul>
          </div>
        </div>
        <div class="side-card" id="pFaceCard" hidden>
          <h3>Recognition in group photos</h3>
          <p class="muted" id="pFaceState" role="status"></p>
          <div id="pFaceForm" hidden>
            <label class="fld"><span>Photos of this member (1–5, only their face in each)</span><input type="file" id="pFaceFiles" accept="image/jpeg,image/png,image/webp" multiple /></label>
            <ul class="pface-thumbs" id="pFaceThumbs" aria-live="polite"></ul>
            <label class="fld"><span>How the member agreed (kept on record; they are told)</span><input id="pFaceBasis" maxlength="300" placeholder="e.g. Said yes at the March team meeting" /></label>
            <button type="button" class="btn btn-primary btn-sm" id="pFaceOn" disabled>Turn on recognition</button>
            <p class="muted" style="font-size:12px">Photos are read in this browser and not kept; only a face template is saved. It works at once.</p>
          </div>
          <button type="button" class="btn btn-outline btn-sm" id="pFaceOff" hidden>Turn off and delete template</button>
        </div>
        <div class="side-card">
          <h3>Photo</h3>
          <div class="cover-preview" id="pPhotoPreview"><span>No photo yet</span></div>
          <input type="file" id="pPhotoFile" accept="image/*" hidden />
          <div class="cover-actions"><button type="button" class="btn btn-outline btn-sm" id="pPhotoBtn">Upload photo</button><button type="button" class="btn btn-outline btn-sm" id="pPhotoClear" hidden>Remove</button></div>
          <input id="p_photo" type="hidden" />
        </div>
        <div class="side-card">
          <h3>Celebrations</h3>
          <label class="fld"><span>Birthday (auto-celebrated)</span><input id="p_birthday" type="text" placeholder="MM-DD e.g. 06-22" pattern="\d{2}-\d{2}" /></label>
          <label class="fld"><span>Contact email (for a birthday wish)</span><input id="p_notice_email" type="email" placeholder="name@example.com" autocomplete="off" /></label>
          <label class="fld"><span>Phone (private)</span><input id="p_phone" type="tel" inputmode="tel" placeholder="0803 123 4567" autocomplete="off" aria-describedby="p_phone_hint" /><small id="p_phone_hint" class="muted tiny">Only staff see it. If this person has a member account, it is their member phone too, the one WhatsApp uses.</small></label>
          <label class="fld"><span>Volunteer of the Month (YYYY-MM)</span><input id="p_votm_month" type="text" placeholder="e.g. 2026-06" pattern="\d{4}-\d{2}" /></label>
          <label class="fld"><span>VOTM tribute / reason</span><textarea id="p_votm_reason" rows="2" placeholder="Why they were chosen."></textarea></label>
          <label class="fld"><span>VOTM quote</span><input id="p_votm_quote" placeholder="e.g. A heart for people." /></label>
        </div>
        <div class="side-card">
          <h3>In memory</h3>
          <label class="fld fld-check"><input id="p_late" type="checkbox" /> <span>Mark as late (has passed away)</span></label>
          <label class="fld"><span>Date or year of passing (optional)</span><input id="p_late_on" type="text" placeholder="e.g. 2025 or 2025-03-14" pattern="\d{4}(-\d{2}(-\d{2})?)?" /></label>
          <p class="hint">They stay on the People page in their place, with a Late badge. No birthday email, wishes, contact or questions.</p>
        </div>
        <div class="side-card">
          <h3>Social links</h3>
          <label class="fld"><span>LinkedIn</span><input id="p_li" placeholder="https://linkedin.com/in/…" /></label>
          <label class="fld"><span>Twitter / X</span><input id="p_tw" placeholder="https://x.com/…" /></label>
          <label class="fld"><span>Instagram</span><input id="p_ig" placeholder="https://instagram.com/…" /></label>
          <label class="fld"><span>Facebook</span><input id="p_fb" placeholder="https://facebook.com/…" /></label>
          <label class="fld"><span>TikTok</span><input id="p_tt" placeholder="https://tiktok.com/@…" /></label>
          <label class="fld"><span>YouTube</span><input id="p_yt" placeholder="https://youtube.com/@…" /></label>
          <label class="fld"><span>Website</span><input id="p_web" placeholder="https://…" /></label>
          <label class="fld"><span>Personal link</span><input id="p_pl" placeholder="https://…" /></label>
          <label class="fld"><span>Business</span><input id="p_biz" placeholder="https://…" /></label>
          <label class="fld"><span>Email</span><input id="p_email" type="email" placeholder="name@afrovanguard.org.ng" /></label>
        </div>
      </aside>
    </form>
  </main>

  <!-- CELEBRATIONS -->
  <main class="studio-main" id="celebrationsView" hidden>
    <div class="studio-head">
      <div><h1>Celebrations</h1><p class="muted">Auto-celebrated holidays &amp; dates. Built-ins run automatically; add your own with custom doodle art.</p></div>
      <button class="btn btn-primary" id="newCelBtn">+ Add celebration</button>
    </div>
    <h2 class="cel-h2">Your own celebrations</h2>
    <div class="entry-list" id="celList"></div>
    <div class="cel-yearhead">
      <h2 class="cel-h2">The year’s holidays</h2>
      <div class="cel-yearnav" role="group" aria-label="Year">
        <button type="button" class="btn btn-outline btn-sm" id="celYearPrev" aria-label="Previous year">‹</button>
        <span class="cel-year" id="celYear" aria-live="polite"></span>
        <button type="button" class="btn btn-outline btn-sm" id="celYearNext" aria-label="Next year">›</button>
      </div>
    </div>
    <p class="muted tiny cel-note">These run by themselves, with this year’s real dates. Edit one to change its words or move its date (Eid follows the announced sighting); turn one off to skip it.</p>
    <div class="entry-list" id="celBuiltins"></div>
  </main>

  <!-- PROGRAMME SESSIONS (kept on CACENTRE; lib/ProgrammeSessions.php reads them) -->
  <!-- ENGAGEMENT BOARD (lib/EngagementBoard.php, ADR 0131) -->
  <main class="studio-main" id="engagementboardView" hidden>
    <div class="studio-head">
      <div><h1>Engagement board</h1><p class="muted">What every member has done on the portal: which of the twelve journey steps they finished, how often they use the site, and when they were last seen. Each step counts only when the record that proves it exists. Counts only, never a score.</p></div>
      <a class="btn btn-outline btn-sm" id="ebExport" download>Download the list (CSV)</a>
    </div>
    <div class="pd-kpis" id="ebKpis" aria-live="polite"></div>
    <section class="side-card"><h3>Where members stall</h3><p class="muted tiny">How many members have done each step. Choose a step to list those who have not.</p><div id="ebSteps"></div></section>
    <section class="side-card pd-all"><h3>Every member</h3>
      <div class="eb-filters">
        <label class="fld"><span class="sr-only">Find a member</span><input type="search" id="ebQ" placeholder="Find a member" /></label>
        <label class="fld"><span class="sr-only">Centre</span><select id="ebCentre"><option value="">Every centre</option></select></label>
        <label class="fld"><span class="sr-only">Level</span><select id="ebLevel"><option value="">Every level</option></select></label>
        <label class="fld"><span class="sr-only">Standing</span><select id="ebStanding"><option value="">Every standing</option></select></label>
        <label class="fld"><span class="sr-only">Step not done</span><select id="ebStep"><option value="">Any step</option></select></label>
        <label class="fld"><span class="sr-only">Sort</span><select id="ebSort"><option value="nudge">Needs a nudge first</option><option value="steps">Most steps first</option><option value="recent">Seen most recently</option><option value="days">Most days on the site</option><option value="name">By name</option></select></label>
      </div>
      <p class="muted tiny" id="ebCount" aria-live="polite"></p>
      <div class="pd-table-wrap"><table class="pd-table sui-table" aria-label="Every member, with journey steps and use of the portal"><thead><tr><th scope="col">Member</th><th scope="col">Standing</th><th scope="col">Last seen</th><th scope="col" class="num">Days · 30</th><th scope="col">Steps</th><th scope="col">Next step</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead><tbody id="ebRows"></tbody></table></div>
      <p class="eng-acts" id="ebMoreWrap" hidden><button class="btn btn-outline btn-sm" type="button" id="ebMore">Show more members</button></p>
    </section>
  </main>

  <!-- PEOPLE DESK (cap 'people', lib/PeopleDesk.php) -->
  <main class="studio-main" id="peopledeskView" hidden>
    <div class="studio-head">
      <div><h1>People desk</h1><p class="muted">How the team is doing: who is engaged, what profiles still lack, what people got done, and what they achieved. Counts only, never a score.</p></div>
      <button class="btn btn-outline btn-sm" id="pdRefresh">Refresh figures</button>
    </div>
    <div class="pd-kpis" id="pdKpis" aria-live="polite"></div>
    <div class="pd-grid">
      <section class="side-card"><h3>Needs attention</h3><div id="pdAttention"></div></section>
      <section class="side-card"><h3>Achievements and effectiveness</h3><div id="pdTop"></div></section>
    </div>
    <section class="side-card pd-all"><h3>Everyone</h3>
      <label class="fld"><span class="sr-only">Find a person</span><input type="search" id="pdQ" placeholder="Find a person" /></label>
      <div class="pd-table-wrap"><table class="pd-table sui-table" aria-label="Everyone on the team, with engagement and achievements"><thead><tr><th scope="col">Person</th><th scope="col">Engagement</th><th scope="col">Tasks (90 days)</th><th scope="col">Projects</th><th scope="col">Led</th><th scope="col">Certificates</th><th scope="col">Profile</th><th scope="col"><span class="sr-only">Open</span></th></tr></thead><tbody id="pdRows"></tbody></table></div>
    </section>
  </main>

  <main class="studio-main" id="meetdiaryView" hidden>
    <div class="studio-head">
      <div><h1>Meeting diaries</h1><p class="muted">Meetings posted from Claude by an admin or the secretariat, filed by type and then year. Each is a Diary entry shared with the members who attended, and each action item with a named owner is a task for them. Only members who joined before the start are counted.</p></div>
    </div>
    <div class="md-layout">
      <nav class="md-folders" id="mdFolders" aria-label="Meeting folders"></nav>
      <div class="md-main">
        <form class="md-search" id="mdSearch" role="search">
          <label class="av-sr" for="mdQ">Search meetings</label>
          <input type="search" id="mdQ" placeholder="Search titles, summaries, decisions, actions" autocomplete="off" maxlength="120" />
          <button type="submit" class="btn btn-outline btn-sm">Search meetings</button>
        </form>
        <h2 class="cel-h2" id="mdFolderH">All meetings</h2>
        <div class="entry-list" id="mdList" aria-live="polite"></div>
        <section class="side-card" id="mdDetail" hidden aria-live="polite"></section>
      </div>
    </div>
    <div class="cel-yearhead">
      <h2 class="cel-h2">Commitment in <span id="mdQuarterH"></span></h2>
      <div class="cel-yearnav" role="group" aria-label="Quarter">
        <button type="button" class="btn btn-outline btn-sm" id="mdQPrev" aria-label="Previous quarter">‹</button>
        <span class="cel-year" id="mdQuarter" aria-live="polite"></span>
        <button type="button" class="btn btn-outline btn-sm" id="mdQNext" aria-label="Next quarter">›</button>
      </div>
    </div>
    <p class="muted tiny">Meetings are the meetings posted here and Circle of Influence sessions. The management roster is expected at every management meeting; at other types, only the people recorded there count. Commitment is meetings attended plus tasks done by their agreed date, over everything expected. CPI is commitment × 10: 500 (50%) earns the quarter's certificate.</p>
    <div class="entry-list" id="mdCommit" aria-live="polite"></div>
  </main>

  <main class="studio-main" id="referencesView" hidden>
    <div class="studio-head">
      <div><h1>Reference letters</h1><p class="muted">A volunteer reference speaks for Afrovanguard, so the member's record comes first: their commitment (CPI), certificates, meetings, tasks, projects and hours. The standard is a CPI of 500 or more last quarter, or a commitment certificate in the last four quarters. Below it, give a reason; a second admin approves the letter.</p></div>
    </div>
    <section class="side-card">
      <h2 class="cel-h2">Check a member's record</h2>
      <label class="fld"><span>Find a member</span><input type="search" id="refQ" placeholder="Name or email" autocomplete="off" /></label>
      <div class="entry-list" id="refFound" aria-live="polite"></div>
      <div id="refRecord" aria-live="polite"></div>
      <form id="refForm" hidden>
        <label class="fld"><span>Addressed to</span><input id="refTo" maxlength="160" required placeholder="e.g. The Admissions Office, University of Lagos" /></label>
        <label class="fld"><span>What the reference is for</span><input id="refPurpose" maxlength="300" required placeholder="e.g. A volunteer placement in community health" /></label>
        <label class="fld" id="refReasonWrap" hidden><span>Why give a reference below the standard</span><textarea id="refReason" maxlength="480" rows="3"></textarea></label>
        <p><button type="submit" class="btn btn-primary" id="refIssueBtn">Issue reference letter</button> <span class="muted tiny" id="refMsg" role="status"></span></p>
      </form>
    </section>
    <h2 class="cel-h2">Letters issued</h2>
    <div class="entry-list" id="refList" aria-live="polite"></div>
  </main>

  <main class="studio-main" id="vdocsView" hidden>
    <div class="studio-head">
      <div><h1>Document register</h1><p class="muted">Every document we issue can be checked at <span id="vdBase">verify.afrovanguard.org.ng</span>. Certificates, receipts and reference letters are checked from their own records. Register here the letters and papers no system makes: an internship letter from CACENTRE, an attestation from NGV, a letter of introduction. Each gets a code to print on it. Withdrawing one needs a second admin, and it then shows as withdrawn, never as missing.</p></div>
    </div>
    <section class="side-card">
      <h2 class="cel-h2">Check a code</h2>
      <form id="vdCheckForm" class="vd-row">
        <label class="fld"><span>Code or link</span><input id="vdCheckCode" maxlength="400" placeholder="AVR-…, NGG-…, CAC-…, or a pasted link" autocomplete="off" /></label>
        <p><button type="submit" class="btn btn-outline">Check code</button></p>
      </form>
      <div id="vdCheckOut" aria-live="polite"></div>
    </section>
    <section class="side-card">
      <h2 class="cel-h2">Register a document</h2>
      <form id="vdForm">
        <label class="fld"><span>Issued by</span><select id="vdIssuer" required></select></label>
        <label class="fld"><span>Kind</span><select id="vdKind" required></select></label>
        <label class="fld"><span>What it is</span><input id="vdTitle" maxlength="160" required placeholder="e.g. Letter of internship placement" /></label>
        <label class="fld"><span>Issued to</span><input id="vdHolder" maxlength="120" required placeholder="Full name, as printed" /></label>
        <label class="fld"><span>Their email (optional)</span><input id="vdEmail" type="email" maxlength="160" /></label>
        <label class="fld"><span>Date issued</span><input id="vdIssued" type="date" required /></label>
        <label class="fld"><span>Signed by (optional)</span><input id="vdSigned" maxlength="120" /></label>
        <label class="fld"><span>Your reference (optional)</span><input id="vdRef" maxlength="80" placeholder="e.g. CAC/HR/2026/014" /></label>
        <label class="fld"><span>Private note (optional)</span><textarea id="vdNote" maxlength="500" rows="2"></textarea></label>
        <p><button type="submit" class="btn btn-primary" id="vdBtn">Register document</button> <span class="muted tiny" id="vdMsg" role="status"></span></p>
      </form>
      <div id="vdNew" aria-live="polite"></div>
    </section>
    <h2 class="cel-h2">Registered documents</h2>
    <label class="fld"><span>Find</span><input type="search" id="vdQ" placeholder="Name, title or code" autocomplete="off" /></label>
    <div class="entry-list" id="vdList" aria-live="polite"></div>
  </main>

  <main class="studio-main" id="appointmentsView" hidden>
    <div class="studio-head">
      <div><h1>Roles &amp; reporting</h1><p class="muted">Who holds which role, in which department or project, and who they report to. One person can hold several roles. Appointing a lead or coordinator needs a second admin. Roles are ended with a reason, never deleted: they are the person's record of service. You never appoint, change or end your own role. Volunteer placements come in automatically each morning.</p></div>
    </div>
    <section class="side-card" aria-labelledby="pplSumH">
      <h2 class="cel-h2" id="pplSumH">The membership at a glance</h2>
      <div id="pplSummary" aria-live="polite"><p class="muted">Loading…</p></div>
    </section>
    <div class="vd-row" role="group" aria-label="Filter roles">
      <label class="fld"><span>Search</span><input id="apQ" type="search" maxlength="80" placeholder="Name, email or role title" /></label>
      <label class="fld"><span>Department</span><select id="apDept"><option value="">All departments</option></select></label>
      <label class="fld"><span>Project</span><select id="apProj"><option value="">Any</option><option value="0">Organisation-wide</option></select></label>
      <label class="fld"><span>Show</span><select id="apStatus"><option value="active">Current roles</option><option value="ended">Ended roles</option><option value="all">All</option></select></label>
      <label class="fld fld-check"><input type="checkbox" id="apNoBoss" /> <span>Nobody to report to</span></label>
      <p class="muted tiny" id="apCounts" aria-live="polite"></p>
    </div>
    <p>
      <button type="button" class="btn btn-primary" id="apNewBtn" aria-expanded="false" aria-controls="apForm">Appoint someone</button>
      <button type="button" class="btn btn-outline" id="apSyncBtn">Check volunteer placements</button>
    </p>
    <form id="apForm" class="side-card" hidden>
      <h2 class="cel-h2">Appoint someone</h2>
      <div class="vd-row">
        <label class="fld"><span>Member</span><input id="apWho" type="search" maxlength="80" placeholder="Type a name" autocomplete="off" required aria-describedby="apWhoHint" /></label>
        <input type="hidden" id="apWhoId" />
        <label class="fld"><span>Reports to</span><input id="apBoss" type="search" maxlength="80" placeholder="Type a name (optional)" autocomplete="off" /></label>
        <input type="hidden" id="apBossId" />
      </div>
      <div class="muted tiny" id="apWhoHint" aria-live="polite"></div>
      <div class="entry-list" id="apPick" aria-live="polite"></div>
      <label class="fld"><span>Role from the directory</span><select id="apRole" aria-describedby="apRoleHint"><option value="">A role the directory does not have</option></select></label>
      <p class="muted tiny" id="apRoleHint">Choosing a role fills in its title, kind, department and duties. Make the title specific if you like, e.g. "STS Media Documentation Officer".</p>
      <div class="vd-row">
        <label class="fld"><span>Role title</span><input id="apTitle" maxlength="120" required placeholder="e.g. Documentation officer" /></label>
        <label class="fld"><span>Kind</span><select id="apKind"></select></label>
        <label class="fld"><span>Department</span><select id="apFDept" required></select></label>
        <label class="fld"><span>Project</span><select id="apFProj"><option value="0">Organisation-wide</option></select></label>
      </div>
      <div class="vd-row">
        <label class="fld"><span>Starts</span><input id="apStart" type="date" /></label>
        <label class="fld"><span>Planned end (optional)</span><input id="apEnd" type="date" /></label>
      </div>
      <label class="fld"><span>Duties (optional)</span><textarea id="apDuties" rows="3" maxlength="1000"></textarea></label>
      <div class="vd-row">
        <label class="fld"><span>Expected deliverables (optional)</span><textarea id="apDeliv" rows="2" maxlength="1000" placeholder="e.g. Photographs of every STS event, filed within a week"></textarea></label>
        <label class="fld"><span>Review date (optional)</span><input id="apReview" type="date" aria-describedby="apReviewHint" /></label>
      </div>
      <p class="muted tiny" id="apReviewHint">On the review date, whoever they report to is reminded to review what was delivered.</p>
      <p class="muted tiny" id="apAuthNote" hidden>A lead or coordinator has authority over others, so a second admin approves this appointment before it starts.</p>
      <p><button type="submit" class="btn btn-primary">Appoint member</button> <button type="button" class="btn btn-outline" id="apCancel">Close form</button></p>
    </form>
    <div class="entry-list" id="apList" aria-live="polite"></div>
    <details class="side-card" id="apDirWrap">
      <summary><b>Role directory</b> <span class="muted tiny" id="apDirSum"></span></summary>
      <p class="muted tiny">The framework's catalogue of functions (sections A–I), with how many people hold each now. A role nobody holds is vacant.</p>
      <div id="apDir"></div>
    </details>
  </main>

  <main class="studio-main" id="peopledashView" hidden>
    <div class="studio-head">
      <div><h1>People dashboard</h1><p class="muted">The membership at a glance (framework §16.1): who is active, where people serve, cycles, opportunities, tasks, training and volunteering. Counts only, never a name, a goal or a task title. Read live from the records.</p></div>
    </div>
    <div id="pdBody" aria-live="polite"><p class="muted">Loading…</p></div>
  </main>

  <main class="studio-main" id="cyclesView" hidden>
    <div class="studio-head">
      <div><h1>COI — Cycles of Influence</h1><p class="muted">The Circle of Influence's wider layer: one community for each area of growth, formed from members' goals for the year. A cycle's small groups are COI circles (a Lead and up to five Vanguards, meeting weekly): add a circle and its people are in the cycle, and its Influence Sessions become the cycle's record. You see how many members have goals in each area, never who or what they wrote; inviting tells those members themselves, and joining is their choice.</p></div>
    </div>
    <div id="cySum" aria-live="polite"></div>
    <section class="side-card" aria-labelledby="cySugH">
      <h2 class="cel-h2" id="cySugH">Where cycles are needed</h2>
      <div id="cySuggest" aria-live="polite"><p class="muted">Loading…</p></div>
    </section>
    <p><button type="button" class="btn btn-primary" id="cyNewBtn" aria-expanded="false" aria-controls="cyForm">Form a cycle</button></p>
    <form id="cyForm" class="side-card" hidden>
      <h2 class="cel-h2">Form a cycle</h2>
      <div class="vd-row">
        <label class="fld"><span>Area of growth</span><select id="cyCat" required></select></label>
        <label class="fld"><span>Name</span><input id="cyName" maxlength="120" placeholder="e.g. Technology &amp; Innovation" /></label>
      </div>
      <label class="fld"><span>Purpose</span><textarea id="cyPurpose" rows="2" maxlength="600" required placeholder="What members will grow towards together"></textarea></label>
      <label class="fld"><span>Learning objectives (optional)</span><textarea id="cyObj" rows="2" maxlength="1500"></textarea></label>
      <label class="fld"><span>Courses and reading (optional)</span><textarea id="cyRes" rows="2" maxlength="1500"></textarea></label>
      <div class="vd-row">
        <label class="fld"><span>When it meets (optional)</span><input id="cyMeets" maxlength="160" placeholder="e.g. Every other Saturday, 10:00, on Meet" /></label>
        <label class="fld"><span>Coordinator (optional)</span><input id="cyCo" type="search" maxlength="80" placeholder="Type a name" autocomplete="off" /></label>
        <input type="hidden" id="cyCoId" />
      </div>
      <div class="entry-list" id="cyPick" aria-live="polite"></div>
      <p><button type="submit" class="btn btn-primary">Form cycle</button> <button type="button" class="btn btn-outline" id="cyCancel">Close form</button></p>
    </form>
    <div class="entry-list" id="cyList" aria-live="polite"></div>
  </main>

  <main class="studio-main" id="partnersView" hidden>
    <div class="studio-head">
      <div><h1>Partnerships</h1><p class="muted">Enquiries sent from <a href="/partner/" target="_blank" rel="noopener">/partner/</a> by organisations and people who want to partner. Take one so everybody can see who is answering, and reply from here: the reply is emailed to them and kept on the enquiry, and their answer comes back to <span id="pnTeam">the team's address</span>. Notes are for the team only. An enquiry nobody takes is late after five days. You never handle an enquiry sent from your own address.</p></div>
    </div>
    <div class="vd-row" role="group" aria-label="Show">
      <label class="fld"><span>Show</span><select id="pnStatus"><option value="open">Open (not answered and in conversation)</option><option value="new">Not answered yet</option><option value="talking">In conversation</option><option value="agreed">Partnership agreed</option><option value="declined">Not going ahead</option><option value="closed">Closed</option><option value="all">All</option></select></label>
      <p class="muted tiny" id="pnCounts" aria-live="polite"></p>
    </div>
    <div class="entry-list" id="pnList" aria-live="polite"></div>
  </main>

  <main class="studio-main" id="reviewsView" hidden>
    <div class="studio-head">
      <div><h1>Reviews</h1><p class="muted">Testimonies people send to Afrovanguard and to profiles on the People page. Our AI reads each one first: <span id="rvAuto">what it passes goes up at once</span>, what it is unsure of waits here, and spam is rejected (you can still publish it). You never decide a testimony you wrote or one about you. Featured ones also show on the homepage wall. Erasing needs a second admin.</p></div>
    </div>
    <div class="vd-row" role="group" aria-label="Show">
      <label class="fld"><span>Show</span><select id="rvStatus"><option value="pending">Waiting</option><option value="published">Published</option><option value="rejected">Rejected</option><option value="hidden">Hidden</option><option value="all">All</option></select></label>
      <p class="muted tiny" id="rvCounts" aria-live="polite"></p>
    </div>
    <div class="entry-list" id="rvList" aria-live="polite"></div>
    <section class="side-card">
      <h2 class="cel-h2">Homepage wall pictures</h2>
      <p class="muted tiny">Shown between testimonies on the homepage and on /testimonials/. With none added, the wall uses six pictures from /Images. Only pictures we have the right to show, and no child without a parent’s consent.</p>
      <form id="rvPicForm" class="vd-row">
        <label class="fld"><span>Picture</span><input type="file" id="rvPicFile" accept="image/jpeg,image/png,image/webp" /></label>
        <label class="fld"><span>Or its address</span><input id="rvPicUrl" maxlength="500" placeholder="/Images/summer6.jpg" /></label>
        <label class="fld"><span>Caption (optional)</span><input id="rvPicCap" maxlength="160" /></label>
        <p><button type="submit" class="btn btn-outline" id="rvPicBtn">Add picture</button></p>
      </form>
      <div class="entry-list" id="rvPics" aria-live="polite"></div>
    </section>
    <section class="side-card">
      <h2 class="cel-h2">Google reviews</h2>
      <p class="muted tiny" id="rvGoogle">Set GOOGLE_PLACES_KEY and GOOGLE_PLACE_ID in System → Setup → Testimonies and reviews to show Afrovanguard’s Google rating and up to five Google reviews on the wall.</p>
      <p><button type="button" class="btn btn-outline btn-sm" id="rvGoogleBtn">Fetch Google reviews now</button></p>
    </section>
  </main>

  <main class="studio-main" id="galleryView" hidden>
    <div class="studio-head">
      <div><h1>Gallery</h1><p class="muted">The albums on <a href="/gallery/" target="_blank" rel="noopener">/gallery/</a>. Published project records with photos shown on them become albums by themselves. Every photo needs a short description for people who cannot see it. Only photos we have the right to show, and no child without a parent’s consent.</p></div>
    </div>
    <section class="side-card">
      <h2 class="cel-h2">Album details</h2>
      <form id="glForm">
        <input type="hidden" id="glId" />
        <div class="vd-row">
          <label class="fld"><span>Title</span><input id="glTitle" maxlength="120" required /></label>
          <label class="fld"><span>Expression</span><select id="glInit"></select></label>
          <label class="fld"><span>Date (optional)</span><input type="date" id="glDate" /></label>
          <label class="fld"><span>Place (optional)</span><input id="glPlace" maxlength="120" /></label>
        </div>
        <label class="fld"><span>A line about it (optional)</span><textarea id="glBlurb" maxlength="500" rows="2"></textarea></label>
        <p><button type="submit" class="btn btn-primary" id="glSave">Make album</button> <button type="button" class="btn btn-outline" id="glNew" hidden>Start a new album</button></p>
      </form>
    </section>
    <div id="glList" aria-live="polite"></div>
  </main>

  <main class="studio-main" id="recordsView" hidden>
    <div class="studio-head">
      <div><h1>Project records</h1><p class="muted">Every project, and whether it is on the public projects page. To publish, a project needs a summary and something done: an event or a report. You never decide a project you are part of.</p></div>
      <div><button type="button" class="btn btn-primary" id="paOpen" aria-expanded="false" aria-controls="paForm">Add a project</button></div>
    </div>
    <form id="paForm" class="card" hidden novalidate aria-labelledby="paH">
      <div class="pa-head"><h2 id="paH">Add a project</h2><button type="button" class="btn btn-ghost btn-sm" id="paClose" aria-label="Close the form">Close</button></div>
      <p class="muted tiny">Add what you have now; the lead is told and can add the rest from their portal. A project you would lead, start from your own portal.</p>
      <fieldset class="pa-set" id="paTypeSet" aria-describedby="paTypeHelp"><legend>Type</legend>
        <div class="pa-types" id="paTypes">
          <label class="pa-type"><input type="radio" name="kind" value="solo" required> <span><strong>Solo</strong><small>One member did it on their own.</small></span></label>
          <label class="pa-type"><input type="radio" name="kind" value="collaborative"> <span><strong>Collaborative</strong><small>A team, or partners from outside, worked on it together.</small></span></label>
          <label class="pa-type"><input type="radio" name="kind" value="general"> <span><strong>General</strong><small>Afrovanguard's own work, run by the organisation.</small></span></label>
        </div>
        <p class="muted tiny" id="paTypeHelp">The type decides the rest of the form: a solo project has no team or partners; a collaborative one needs at least one of them.</p>
      </fieldset>
      <fieldset class="pa-set"><legend>The basics</legend>
        <div class="pa-grid">
          <label class="fld pa-span"><span>Title</span><input name="title" required minlength="4" maxlength="120" placeholder="e.g. Saturday reading drive, Egbeda"></label>
          <label class="fld"><span>Expression</span><select name="parent_id" id="paParent"><option value="0">Across Afrovanguard</option></select></label>
          <div class="fld"><label for="paLeadQ"><span>Lead</span></label><input id="paLeadQ" type="search" autocomplete="off" placeholder="Type their name" aria-describedby="paLeadHelp"><input type="hidden" name="lead_id" id="paLead" value="0">
            <p class="muted tiny" id="paLeadHelp">Only active members and volunteers are listed.</p>
            <div id="paLeads" role="listbox" aria-label="People who could lead it"></div></div>
        </div>
      </fieldset>
      <fieldset class="pa-set"><legend>What it is and when</legend>
        <label class="fld"><span>Summary</span><textarea name="summary" id="paSummary" rows="4" maxlength="2000" aria-describedby="paSumHelp" placeholder="What it is, who it is for, and what it changed."></textarea></label>
        <p class="muted tiny" id="paSumHelp">Opens the public record. <span id="paSumCount">0</span> characters; <span class="pa-sum-min">60</span> or more to publish.</p>
        <div class="pa-grid pa-grid-4">
          <label class="fld"><span>Status</span><select name="status" id="paStatus" aria-describedby="paStatusHelp"><option value="active">Under way</option><option value="completed">Completed</option></select></label>
          <label class="fld"><span>Starts <small>optional</small></span><input type="date" name="starts_on"></label>
          <label class="fld"><span>Ends <small id="paEndsNote">optional</small></span><input type="date" name="ends_on"></label>
          <label class="fld"><span>Place <small>optional</small></span><input name="location" maxlength="120" placeholder="e.g. Ikeja, Lagos"></label>
        </div>
        <p class="muted tiny" id="paStatusHelp" hidden>A completed project needs the date it ended.</p>
      </fieldset>
      <fieldset class="pa-set" id="paTeamSet"><legend>The team</legend>
        <p class="muted tiny" id="paTeamHelp">Who else took part, besides the lead. Each is told and can say "I was not part of this". You cannot add yourself.</p>
        <label class="fld"><span>Add someone</span><input id="paTeamQ" type="search" autocomplete="off" placeholder="Type two letters of their name" aria-describedby="paTeamHelp"></label>
        <div id="paTeamFound" role="listbox" aria-label="People who could be on the team"></div>
        <ul id="paTeam" class="pa-chips" aria-label="On the team" hidden></ul>
      </fieldset>
      <fieldset class="pa-set" id="paPartnerSet"><legend>Who worked with us</legend>
        <p class="muted tiny">Organisations, schools, companies, government bodies, communities and individuals that backed the work. They show under "Who worked with us" on its page.</p>
        <div id="paPartners"></div>
        <button type="button" class="btn btn-outline btn-sm" id="paAddPartner">Add a partner</button>
      </fieldset>
      <fieldset class="pa-set"><legend>What happened</legend>
        <p class="muted tiny">What has happened: meetings, outreach, workshops, launches, visits. How many came adds up to the people it reached.</p>
        <div id="paEvents"></div>
        <button type="button" class="btn btn-outline btn-sm" id="paAddEvent">Add an event</button>
      </fieldset>
      <fieldset class="pa-set"><legend>Evidence</legend>
        <p class="muted tiny">Photos (JPEG, PNG or WebP, up to 8 MB), PDF documents (up to 10 MB) and links. None of it is public, even once the record is: the lead chooses what the public sees, and a photo needs everyone's consent first.</p>
        <div id="paEvidence"></div>
        <div class="vd-row"><button type="button" class="btn btn-outline btn-sm" data-pa-add-ev="photo">Add a photo</button> <button type="button" class="btn btn-outline btn-sm" data-pa-add-ev="document">Add a document</button> <button type="button" class="btn btn-outline btn-sm" data-pa-add-ev="link">Add a link</button></div>
      </fieldset>
      <div class="pa-foot">
        <div class="pa-ready" id="paReady" aria-live="polite">
          <span class="pa-ready-h">To publish</span>
          <span class="pa-check" data-check="summary">Summary of <span class="pa-sum-min">60</span>+ characters</span>
          <span class="pa-check" data-check="done">An event</span>
        </div>
        <label class="pa-pub"><input type="checkbox" name="publish" id="paPublish" disabled> Publish on the projects page when added</label>
        <div class="pa-btns"><button type="submit" class="btn btn-primary" id="paSubmit">Add project</button> <button type="button" class="btn btn-outline" id="paCancel">Cancel adding</button></div>
      </div>
    </form>
    <div class="pr-tabs" id="prTabs" role="tablist" aria-label="Projects by where they stand"></div>
    <div class="entry-list" id="prList" role="tabpanel" aria-live="polite"></div>
    <!-- The hero of each expression's page (lib/ExpressionHero.php, ADR 0084). -->
    <section class="eh-sec" aria-labelledby="ehH">
      <h2 id="ehH">Expression pages</h2>
      <p class="muted">The hero at the top of each expression's page: its photo, words, layout and colour. Anything you leave empty uses that expression's own default. Changes show on the page as soon as you save.</p>
      <div id="ehList" aria-live="polite"><p class="muted">Loading…</p></div>
    </section>
  </main>

  <main class="studio-main" id="sessionsView" hidden>
    <div class="studio-head">
      <div><h1>Programme sessions</h1><p class="muted">TONI, MEDI, SUMMER and DOMI. CACENTRE keeps one calendar for every site. The portal shows the session that is running, and the homepage counts down to the next one.</p></div>
      <div class="editor-actions">
        <button type="button" class="btn btn-outline btn-sm" id="psRefreshBtn">Fetch now</button>
        <a class="btn btn-primary" id="psEditLink" href="#" target="_blank" rel="noopener" hidden>Edit in CACENTRE ↗</a>
      </div>
    </div>
    <p class="ps-src" id="psSrc" aria-live="polite"></p>
    <div class="ps-now" id="psNow" aria-live="polite"></div>
    <div class="cel-yearhead">
      <h2 class="cel-h2">Sessions in <span id="psYearH"></span></h2>
      <div class="cel-yearnav" role="group" aria-label="Year">
        <button type="button" class="btn btn-outline btn-sm" id="psYearPrev" aria-label="Previous year">‹</button>
        <span class="cel-year" id="psYear" aria-live="polite"></span>
        <button type="button" class="btn btn-outline btn-sm" id="psYearNext" aria-label="Next year">›</button>
      </div>
    </div>
    <div class="entry-list" id="psList"></div>
  </main>

  <!-- EVENTS: ours (lib/SiteEvents.php) and Africa GATES's (lib/AvEvents.php) -->
  <main class="studio-main" id="eventsView" hidden>
    <div class="studio-head">
      <div><h1>Events</h1><p class="muted">Afrovanguard’s own events go on the site’s <a href="/events/" target="_blank" rel="noopener" style="text-decoration:underline">events page</a>, the homepage and the portal calendar. Africa GATES events are added there and shown here beside ours.</p></div>
      <div class="editor-actions">
        <a class="btn btn-outline btn-sm" href="/events/calendar.ics" target="_blank" rel="noopener">Calendar feed (.ics)</a>
        <button type="button" class="btn btn-primary" id="evNewBtn">New event</button>
      </div>
    </div>
    <p class="ps-src" id="evGoogle" aria-live="polite"></p>
    <h2 class="cel-h2">Coming up</h2>
    <div class="entry-list" id="evUpList"></div>
    <div class="cel-yearhead">
      <h2 class="cel-h2">From Africa GATES</h2>
      <div class="editor-actions">
        <button type="button" class="btn btn-outline btn-sm" id="evGatesRefresh">Fetch now</button>
        <a class="btn btn-outline btn-sm" id="evGatesAdmin" href="#" target="_blank" rel="noopener">Manage on Africa GATES ↗</a>
      </div>
    </div>
    <p class="ps-src" id="evGatesSrc" aria-live="polite"></p>
    <div class="entry-list" id="evGatesList"></div>
    <details class="ev-past"><summary class="cel-h2">Past events</summary><div class="entry-list" id="evPastList"></div></details>
  </main>

  <!-- EVENT EDITOR -->
  <main class="studio-main" id="evEditView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="evBackBtn">← All events</button>
      <div class="editor-actions">
        <a class="btn btn-outline btn-sm" id="evViewLink" href="#" target="_blank" rel="noopener" hidden>View the event page ↗</a>
        <button class="btn btn-outline btn-sm" id="evDeleteBtn" hidden>Delete</button>
        <button class="btn btn-primary btn-sm" id="evSaveBtn">Save event</button>
      </div>
    </div>
    <form id="evForm" class="editor-grid" novalidate>
      <div class="editor-main">
        <h2 class="cel-h2" id="evEditH" tabindex="-1">New event</h2>
        <label class="fld"><span>Title</span><input id="ev_title" maxlength="200" required placeholder="e.g. Leadership Roundtable: Lagos" /></label>
        <label class="fld"><span>One-line summary</span><input id="ev_summary" maxlength="255" placeholder="Shown on the cards and in search results." /></label>
        <label class="fld"><span>Description</span><textarea id="ev_body" rows="7" maxlength="8000" placeholder="What happens, who it is for, what to bring. Blank lines start new paragraphs."></textarea></label>
        <div class="fld-row">
          <label class="fld"><span>Starts</span><input id="ev_start" type="datetime-local" required /></label>
          <label class="fld"><span>Ends (optional)</span><input id="ev_end" type="datetime-local" /></label>
        </div>
        <label class="fld checkbox"><input type="checkbox" id="ev_allday" /> <span>All day (no times)</span></label>
        <div class="fld-row">
          <label class="fld"><span>Venue</span><input id="ev_venue" maxlength="200" placeholder="e.g. CACENTRE Hall" /></label>
          <label class="fld"><span>City or area</span><input id="ev_location" maxlength="160" placeholder="e.g. Ikeja, Lagos" /></label>
        </div>
        <label class="fld"><span>Online link (optional)</span><input id="ev_online" type="url" placeholder="https://meet.google.com/…" /></label>
        <label class="fld"><span>RSVP or registration link (optional)</span><input id="ev_rsvp" type="url" placeholder="https://…" /></label>
        <div class="fld-row">
          <label class="fld"><span>Repeats</span><select id="ev_repeat"></select></label>
          <label class="fld"><span>Last date it repeats (optional)</span><input id="ev_repeat_until" type="date" /></label>
        </div>
        <p class="muted small" id="ev_repeat_note">A repeating event is one event: the calendar, the weekly list and subscribers' calendars show every date. Cancel it once to stop them all.</p>
      </div>
      <aside class="editor-side">
        <div class="side-card">
          <h3>Publishing</h3>
          <label class="fld"><span>Status</span><select id="ev_status"></select></label>
          <label class="fld"><span>Who sees it</span><select id="ev_audience"></select></label>
          <p class="muted tiny">Only “Everyone” events get a public page and appear on the homepage. The others show in the portal for those signed in.</p>
          <label class="fld"><span>Category</span><select id="ev_category"><option value="">None</option></select></label>
        </div>
        <div class="side-card">
          <h3>Cover</h3>
          <div class="cover-preview" id="evCoverPreview"><span>No cover</span></div>
          <label class="btn btn-outline btn-sm">Upload image<input type="file" id="evCoverFile" accept="image/*" hidden /></label>
          <button type="button" class="btn btn-outline btn-sm" id="evCoverClear" hidden>Remove</button>
        </div>
        <div class="side-card" id="evGoogleCard" hidden>
          <h3>Google Calendar</h3>
          <p class="muted tiny" id="evGoogleNote"></p>
        </div>
      </aside>
    </form>
  </main>

  <!-- PROGRAMME SESSION: what happened here in it -->
  <main class="studio-main" id="psEditView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="psBackBtn">← All sessions</button>
    </div>
    <div class="editor-grid">
      <div class="editor-main">
        <h2 class="cel-h2" id="psEditH" tabindex="-1"></h2>
        <p id="psDetail" class="ps-detail"></p>
        <div class="cover-preview ps-cover" id="psCoverPreview" hidden></div>
      </div>
      <aside class="editor-side">
        <div class="side-card" id="psReport">
          <h3>Here, in this session</h3>
          <div id="psReportBody" aria-live="polite"></div>
        </div>
      </aside>
    </div>
  </main>

  <!-- CELEBRATION EDITOR -->
  <main class="studio-main" id="celEditView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="celBackBtn">← All celebrations</button>
      <div class="editor-actions">
        <button class="btn btn-outline btn-sm" id="celDeleteBtn" hidden>Delete</button>
        <button class="btn btn-primary btn-sm" id="celSaveBtn">Save celebration</button>
      </div>
    </div>
    <form id="celForm" class="editor-grid">
      <div class="editor-main">
        <label class="fld"><span>Name</span><input id="c_name" placeholder="e.g. Eid Mubarak" required /></label>
        <label class="fld"><span>Message</span><textarea id="c_message" rows="3" placeholder="The festive line shown in the banner."></textarea></label>
        <label class="fld"><span>Override a built-in (optional key)</span><input id="c_key" placeholder="e.g. christmas — leave blank for a new celebration" /></label>
        <p class="muted tiny" id="c_builtinNote" hidden>Leave the name or message empty to keep the calendar’s own words, which count the years by themselves.</p>
      </div>
      <aside class="editor-side">
        <div class="side-card">
          <h3>Live preview</h3>
          <p class="muted tiny cel-pv-note">Exactly what members see in the banner on the day.</p>
          <div class="cel-preview" id="celPreview" aria-live="polite"></div>
        </div>
        <div class="side-card">
          <h3>When &amp; style</h3>
          <label class="fld"><span>Date (MM-DD)</span><input id="c_md" placeholder="12-25" pattern="\d{2}-\d{2}" required /></label>
          <label class="fld" id="c_onWrap" hidden><span>This year’s date</span><input id="c_on" type="date" /></label>
          <label class="fld"><span>Scope</span><select id="c_scope"><option value="internal">Internal</option><option value="african">African</option><option value="international">International</option></select></label>
          <label class="fld"><span>Emoji</span><input id="c_emoji" placeholder="🎉" maxlength="4" /></label>
          <label class="fld"><span>Theme colour</span><input id="c_theme" type="color" value="#f3b416" /></label>
          <label class="fld checkbox"><input type="checkbox" id="c_enabled" checked /> <span>Enabled</span></label>
        </div>
        <div class="side-card">
          <h3>Doodle art (optional)</h3>
          <div class="cover-preview" id="cDoodlePreview"><span>No art — uses emoji + colour</span></div>
          <input type="file" id="cDoodleFile" accept="image/*" hidden />
          <div class="cover-actions"><button type="button" class="btn btn-outline btn-sm" id="cDoodleBtn">Upload art</button><button type="button" class="btn btn-outline btn-sm" id="cDoodleClear" hidden>Remove</button></div>
          <input id="c_doodle" type="hidden" />
          <p class="muted tiny">Shown in place of the logo on the day (Google-doodle style). Wide transparent PNG works best.</p>
        </div>
      </aside>
    </form>
  </main>

  <!-- COMMUNITIES (Google Chat Spaces / Groups shown in the member portal) -->
  <main class="studio-main" id="communitiesView" hidden>
    <div class="studio-head">
      <div><h1>Communities</h1><p class="muted">Google Chat Spaces &amp; Groups shown to members in the portal. Members open them in Google — already signed in.</p></div>
      <button class="btn btn-primary" id="newCommBtn">+ Add community</button>
    </div>
    <div class="entry-list" id="commList"></div>
  </main>

  <!-- COMMUNITY EDITOR -->
  <main class="studio-main" id="commEditView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="commBackBtn">← All communities</button>
      <div class="editor-actions">
        <button class="btn btn-outline btn-sm" id="commDeleteBtn" hidden>Delete</button>
        <button class="btn btn-primary btn-sm" id="commSaveBtn">Save community</button>
      </div>
    </div>
    <form id="commForm" class="editor-grid">
      <div class="editor-main">
        <label class="fld"><span>Name</span><input id="m_name" placeholder="e.g. All-hands" required /></label>
        <label class="fld"><span>Description</span><textarea id="m_description" rows="2" placeholder="A short line shown under the name."></textarea></label>
        <label class="fld"><span>Link (https://)</span><input id="m_url" type="url" placeholder="https://chat.google.com/room/… or a Groups URL" required /></label>
        <p class="muted tiny">Open the Space in Google Chat → ⋮ → Copy link; or use a Group’s groups.google.com URL.</p>
      </div>
      <aside class="editor-side">
        <div class="side-card">
          <h3>Display</h3>
          <label class="fld"><span>Sort order</span><input id="m_sort" type="number" value="0" /></label>
          <label class="fld checkbox"><input type="checkbox" id="m_enabled" checked /> <span>Shown to members</span></label>
        </div>
      </aside>
    </form>
  </main>

  <!-- WEBHOOKS + INTEGRATIONS (outbound + inbound) -->
  <main class="studio-main" id="webhooksView" hidden>
    <div class="studio-head">
      <div><h1>Webhooks &amp; integrations</h1><p class="muted">Send signed JSON to other systems when things happen here, and let trusted apps call in. Events are queued and sent by the scheduled jobs (<code>tasks/cron.php</code>, every five minutes), never inside the page that caused them. A failed delivery is retried with growing gaps; an endpoint that fails <span id="whPauseAfter">10</span> times in a row is paused and the Super Admins are emailed. How receivers check the signature: <code>docs/webhooks.md</code>.</p></div>
      <div class="editor-actions"><button class="btn btn-outline" id="whRunBtn">↻ Run queue now</button><button class="btn btn-primary" id="newWhBtn">+ Add endpoint</button></div>
    </div>
    <div class="side-card" id="whReveal" hidden style="max-width:680px;margin-bottom:20px">
      <h3 id="whRevealTitle">Signing secret</h3>
      <p class="muted tiny" style="margin:0 0 6px">Copy it into the receiving system now. It is shown only this once; if it is lost, rotate it.</p>
      <code id="whSecret" class="at-token"></code>
      <p style="margin:10px 0 0"><button type="button" class="btn btn-outline btn-sm" id="whCopySecret">Copy secret</button> <button type="button" class="btn btn-outline btn-sm" id="whHideSecret">Hide secret</button></p>
    </div>
    <div class="entry-list" id="whList"></div>
    <h2 style="font-family:var(--font-heading);font-size:22px;margin:28px 0 12px">Recent deliveries</h2>
    <div id="whDeliveries"></div>

    <h2 style="font-family:var(--font-heading);font-size:22px;margin:34px 0 6px">API tokens (inbound)</h2>
    <p class="muted" style="margin:0 0 14px">Bearer tokens that let apps/other sites call <code>/integrations/api.php</code> — post as the official Afrovanguard bot, emit events, or read the community feed. API reference: <code>docs/integrations.md</code> in the code repository.</p>
    <div class="side-card" style="max-width:680px;margin-bottom:20px">
      <h3>Create a token</h3>
      <label class="fld"><span>Name (what is this for?)</span><input id="atName" placeholder="e.g. Discord announcer" /></label>
      <div class="fld"><span>Scopes</span>
        <div id="atScopes" class="at-scopes"></div>
      </div>
      <button type="button" class="btn btn-primary btn-sm" id="atCreate">Create token</button>
      <div id="atReveal" class="at-reveal" hidden>
        <p class="muted tiny" style="margin:14px 0 6px">Copy this now — it is shown only once:</p>
        <code id="atToken" class="at-token"></code>
      </div>
    </div>
    <div class="entry-list" id="atList"></div>
  </main>

  <!-- WEBHOOK EDITOR -->
  <main class="studio-main" id="whEditView" hidden>
    <div class="studio-head">
      <button class="btn btn-outline btn-sm" id="whBackBtn">← All webhooks</button>
      <div class="editor-actions">
        <button class="btn btn-outline btn-sm" id="whDeleteBtn" hidden>Delete endpoint</button>
        <button class="btn btn-primary btn-sm" id="whSaveBtn">Save endpoint</button>
      </div>
    </div>
    <form id="whForm" class="editor-grid">
      <div class="editor-main">
        <label class="fld"><span>Payload URL (https://, a public address)</span><input id="w_url" type="url" placeholder="https://example.com/hooks/afrovanguard" required /></label>
        <div class="fld"><span>Events</span><div id="w_events" class="wh-events"></div></div>
        <p class="muted tiny">Each POST is signed: <code>X-AV-Signature: sha256=HMAC_SHA256(timestamp + "." + body, secret)</code>, with <code>X-AV-Timestamp</code>, <code>X-AV-Event</code> and <code>X-AV-Event-Id</code>. Receivers check the signature and refuse a timestamp more than five minutes old (<code>docs/webhooks.md</code>).</p>
      </div>
      <aside class="editor-side">
        <div class="side-card">
          <h3>Settings</h3>
          <p class="muted tiny" id="w_secret_note">A signing secret is made when you save, and shown once.</p>
          <label class="fld checkbox"><input type="checkbox" id="w_enabled" checked /> <span>Send events to this endpoint</span></label>
        </div>
      </aside>
    </form>
  </main>

  <!-- SYSTEM / HEALTH (configuration & integration status) -->
  <main class="studio-main" id="systemView" hidden>
    <div class="studio-head">
      <div><h1>System</h1><p class="muted">Configuration &amp; integration health — <b style="color:var(--st-ok)">green</b> ready · <b style="color:var(--st-warn)">amber</b> optional/degraded · <b style="color:var(--st-err)">red</b> needs attention.</p></div>
      <button class="btn btn-outline btn-sm" id="sysRefreshBtn">Refresh</button>
    </div>
    <div id="sysHealth"></div>

    <div class="side-card" style="max-width:680px;margin-top:26px">
      <h3>Send a test email</h3>
      <p class="muted" style="margin-top:-4px">Verify delivery end-to-end. Sends the brand template the way any one-to-one message goes (SMTP, then Google Apps Script, …) and reports which road carried it and what failed first.</p>
      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <label class="fld" style="flex:1;min-width:240px;margin:0"><span>To (defaults to ADMIN_EMAIL)</span><input id="mailTestTo" type="email" placeholder="you@example.com" /></label>
        <button type="button" class="btn btn-primary btn-sm" id="mailTestBtn">Send test</button>
      </div>
      <p class="muted tiny" id="mailTestMsg" style="margin-top:10px"></p>
    </div>

    <div class="side-card" style="max-width:680px;margin-top:18px">
      <h3>Google Apps Script</h3>
      <p class="muted" style="margin-top:-4px">The site’s own mail road when SMTP fails: sign-in codes, receipts and replies go out through MailApp from the Google account that deployed <code>apps-script/Afrovanguard_Mail.gs</code> — about 100 recipients a day on Gmail, 1,500 on Workspace. Announcements never use it. Set it up under Rules &amp; AI → Setup → Email (steps in <code>docs/EMAIL-APPS-SCRIPT.md</code>).</p>
      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <button type="button" class="btn btn-outline btn-sm" id="gasCheckBtn">Check Apps Script</button>
        <span class="muted tiny" id="gasCheckMsg"></span>
      </div>
      <div id="gasCheckOut" style="margin-top:10px"></div>
    </div>
  </main>

  <!-- GUIDE (how-to + AI assistant) -->
  <main class="studio-main" id="guideView" hidden>
    <div class="studio-head">
      <div><h1>Guide</h1><p class="muted">How to run the site — and an assistant that answers your questions.</p></div>
    </div>

    <div class="guide-grid">
      <div class="guide-main">
        <div class="guide-ai">
          <h3>Ask the Studio Assistant</h3>
          <p class="muted" style="margin-top:-4px">Ask anything about running the site — “How do I publish a diary entry?”, “How do I add a course?”, “How do I set up email?”</p>
          <div class="guide-chat" id="guideChat" aria-live="polite"></div>
          <form class="guide-ask-form" id="guideForm">
            <input id="guideInput" type="text" autocomplete="off" placeholder="Type your question…" aria-label="Ask the Studio assistant" />
            <button class="btn btn-primary btn-sm" type="submit" id="guideSend">Ask</button>
          </form>
          <div class="guide-suggest" id="guideSuggest">
            <button type="button" class="guide-chip">How do I publish a diary entry?</button>
            <button type="button" class="guide-chip">How do I add a new course?</button>
            <button type="button" class="guide-chip">How do I set up email delivery?</button>
            <button type="button" class="guide-chip">How do I connect a webhook?</button>
          </div>
        </div>

        <div class="guide-howto">
          <h3>How-to — the essentials</h3>
          <details class="guide-acc" open><summary>Publish a Diary entry</summary>
            <ol><li>Open <b>Diary entries</b> in the sidebar (under Content &amp; messages).</li><li>Click <b>+ New entry</b>, write your title and body, add a cover image.</li><li>Set the status to <b>Published</b> and <b>Save</b>. It appears on <code>/diary/</code> immediately.</li><li>Migrating from WordPress? Use <b>↧ Import from WordPress</b> and upload your export <code>.xml</code>.</li></ol>
          </details>
          <details class="guide-acc"><summary>Approve member submissions</summary>
            <ol><li>Open <b>Diary moderation</b> — the badge shows how many are waiting.</li><li>Read each entry, then <b>Approve &amp; publish</b> or <b>Reject</b> (with an optional note).</li></ol>
          </details>
          <details class="guide-acc"><summary>Add or edit an Academy course</summary>
            <ol><li>Open <b>Academy programmes</b> → <b>+ New course</b>; set title, blurb, level and price (free, members, or a NGN amount).</li><li>Open the course’s <b>Curriculum</b> to add modules and lessons (text, video, quiz).</li><li>Set status to <b>Published</b>. Track learners under the course <b>Roster</b> and issue certificates there.</li></ol>
          </details>
          <details class="guide-acc"><summary>Set up email delivery</summary>
            <ol><li>Set <code>SMTP_HOST</code>, <code>SMTP_USERNAME</code> and <code>AV_SMTP_PASSWORD</code> (a 16-char Gmail App Password) via <code>.htaccess</code> <code>SetEnv</code> or <code>config.php</code>.</li><li>Open <b>System</b> → <b>Send a test email</b> to confirm delivery and see which transport was used.</li></ol>
          </details>
          <details class="guide-acc"><summary>Connect a webhook or app token (for bots / agents)</summary>
            <ol><li>Open <b>Webhooks &amp; integrations</b> → <b>New endpoint</b>; paste the destination URL, pick the events, and copy the signing secret.</li><li>Use <b>Send test</b> to verify delivery. For inbound bots/agents, create an <b>App token</b> on the same page.</li></ol>
          </details>
          <details class="guide-acc"><summary>Manage members &amp; access</summary>
            <ol><li>Open <b>Members</b> to search accounts, change access level, or suspend/reactivate.</li><li>Use <b>Team directory</b> for public team profiles, and <b>Sign-in</b> to tune the sign-in security policy.</li></ol>
          </details>
          <details class="guide-acc"><summary>Add audio narration to a Diary post</summary>
            <ol><li>Open the entry in <b>Diary entries</b>; in the <b>Audio narration</b> card, <b>Upload audio</b> (MP3, M4A, OGG or WAV) or paste a URL.</li><li>Save. Readers get a “Listen to this story” player at the top of the post — perfect for a recorded narration or podcast version.</li></ol>
          </details>
          <details class="guide-acc"><summary>Run the COI programme</summary>
            <ol><li>Open <b>COI</b>. Approve mentor applications, pair mentors with mentees, or assign people to a cohort/programme.</li><li>Track sessions and flag inactive pairs; export pairings to CSV. Every change is logged under <b>Activity</b> with one-click undo.</li></ol>
          </details>
          <details class="guide-acc"><summary>Move to a MySQL / PostgreSQL database</summary>
            <ol><li>In cPanel, create an empty MySQL/PostgreSQL database and a user with access to it.</li><li>Open <b>Database</b> (Super Admin). Enter the host, name, user and password, then <b>Test connection</b>.</li><li>Run a <b>Dry run</b> to preview, then <b>Copy the data</b> — every table is copied and its row count checked.</li><li>Press <b>Switch the site now</b>, straight after copying. Anything added since the copy is carried across and every table is checked again; if anything does not match, nothing is switched. <b>Switch back</b> returns the site to its SQLite file.</li></ol>
          </details>
        </div>
      </div>
    </div>
  </main>

  <!-- MENTORSHIP (mentor–mentee management) -->
  <main class="studio-main" id="mentorshipView" hidden>
    <div class="studio-head">
      <div><h1>COI — Circle of Influence</h1><p class="muted">Mentors, mentees and pairings. <b>Org</b> and <b>external</b> pools are kept separate.</p></div>
      <div class="editor-actions">
        <a class="btn btn-outline btn-sm" id="mtExport" href="#" download>↧ Export CSV</a>
        <button class="btn btn-primary btn-sm" id="mtAssignBtn">+ Assign a pairing</button>
      </div>
    </div>

    <div class="seg-toggle" role="tablist" aria-label="Pool">
      <button class="seg-btn active" role="tab" data-seg="org">Org members</button>
      <button class="seg-btn" role="tab" data-seg="external">External</button>
    </div>

    <div class="ov-grid" id="mtStats" style="margin:18px 0 22px"></div>

    <!-- Assign panel (hidden until "Assign a pairing") -->
    <div class="side-card mt-assign" id="mtAssign" hidden style="max-width:720px;margin-bottom:22px">
      <h3>Assign a pairing <span class="muted" id="mtAssignSeg"></span></h3>
      <div class="grid2">
        <label class="fld"><span>Mentor</span><input id="mtMentorSearch" type="text" autocomplete="off" placeholder="Search approved mentors…" /><div class="mt-pick" id="mtMentorPick"></div></label>
        <label class="fld"><span>Mentee</span><input id="mtMenteeSearch" type="text" autocomplete="off" placeholder="Search members…" /><div class="mt-pick" id="mtMenteePick"></div></label>
      </div>
      <div class="grid2">
        <label class="fld"><span>Cohort (optional)</span><select id="mtCohort"><option value="0">— Ongoing (no cohort) —</option></select></label>
        <label class="fld"><span>Programme (optional)</span><input id="mtProgramme" type="text" placeholder="e.g. Street-To-Stardom" /></label>
      </div>
      <p class="muted tiny" id="mtAssignMsg" style="margin:0 0 12px"></p>
      <button class="btn btn-primary btn-sm" id="mtAssignSave" disabled>Create pairing</button>
    </div>

    <div class="studio-subtabs" role="tablist" aria-label="Mentorship sections">
      <button class="subtab active" data-mt="overview">Overview <span class="tab-badge" id="mtOverBadge" hidden></span></button>
      <button class="subtab" data-mt="pairings">Pairings</button>
      <button class="subtab" data-mt="approvals">Mentor approvals <span class="tab-badge" id="mtApprBadge" hidden></span></button>
      <button class="subtab" data-mt="cohorts">Cohorts</button>
      <button class="subtab" data-mt="inactive">Needs attention <span class="tab-badge" id="mtInactBadge" hidden></span></button>
      <button class="subtab" data-mt="health">Health <span class="tab-badge" id="mtHealthBadge" hidden></span></button>
      <button class="subtab" data-mt="promotions">Promotions <span class="tab-badge" id="mtPromoBadge" hidden></span></button>
      <button class="subtab" data-mt="circles">Circles <span class="tab-badge" id="mtCircBadge" hidden></span></button>
    </div>

    <div class="mt-panel coi-dash" id="mtOverview"></div>
    <div class="mt-panel" id="mtPairings" hidden></div>
    <div class="mt-panel" id="mtApprovals" hidden></div>
    <div class="mt-panel" id="mtCohorts" hidden></div>
    <div class="mt-panel" id="mtInactive" hidden></div>
    <div class="mt-panel" id="mtHealth" hidden></div>
    <div class="mt-panel" id="mtPromotions" hidden></div>
    <div class="mt-panel" id="mtCircles" hidden></div>
  </main>

  <!-- TEAM & ROLES (superadmin) -->
  <main class="studio-main" id="adminsView" hidden>
    <div class="studio-head">
      <div><h1>Team &amp; roles</h1><p class="muted">Who can sign in to the Studio, and at what level. <b>Editor</b> = content only · <b>Admin</b> = management + undo · <b>Super&nbsp;Admin</b> = everything (roles, security, database, and every manager &amp; member).</p></div>
    </div>
    <!-- Default Super Admin — auto-provisioned, always present -->
    <div class="side-card" id="adSuperCard" style="max-width:640px;margin-bottom:22px;display:none"></div>
    <div class="side-card" style="max-width:640px;margin-bottom:22px">
      <h3>Grant Studio access</h3>
      <p class="muted" style="margin-top:-4px">The person must have signed in as a member once. The break-glass admin token is always Super Admin.</p>
      <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <label class="fld" style="flex:1;min-width:220px;margin:0"><span>Member email</span><input id="adEmail" type="email" placeholder="name@afrovanguard.org.ng" aria-describedby="adEmailHelp" /></label>
        <label class="fld" style="margin:0"><span>Role</span><select id="adRole"><option value="auditor">Auditor (read-only)</option><option value="editor">Editor</option><option value="admin">Admin</option><option value="superadmin">Super Admin</option></select></label>
        <button class="btn btn-primary btn-sm" id="adAdd" type="button">Grant access</button>
      </div>
      <p class="muted tiny" id="adEmailHelp">Only @afrovanguard.org.ng addresses can be admins — a personal mailbox is one the organisation cannot close.</p>
      <p class="muted tiny" id="adMsg" style="margin-top:10px"></p>
    </div>
    <div class="mt-panel" id="adList"></div>
    <!-- Access review (audit L6, lib/AccessReview.php): last used, second factor, quarterly confirmation -->
    <section class="side-card ar-card" aria-labelledby="arHead">
      <h3 id="arHead">Access review <span class="muted tiny" id="arQuarter"></span></h3>
      <p class="muted" style="margin-top:-4px">Each quarter, confirm that every person still needs the access they hold, or remove it. Nobody confirms their own. Flags: <b>idle</b> = not used for <span id="arDormant">45</span> days · <b>no factor</b> = no second step used for <span id="arMfa">30</span> days · <b>cannot sign in</b> = a Super Admin whose member account is missing or not active.</p>
      <div class="att-table-wrap"><table class="att-table sui-table" aria-label="Studio access to confirm this quarter">
        <caption class="sr-only">Access review</caption>
        <thead><tr><th scope="col">Person</th><th scope="col">Holds</th><th scope="col">Last used</th><th scope="col">Flags</th><th scope="col">This quarter</th></tr></thead>
        <tbody id="arRows"><tr><td colspan="5" class="muted">Loading…</td></tr></tbody>
      </table></div>
      <p class="muted tiny" id="arMsg" role="status" aria-live="polite"></p>
    </section>
    <section class="side-card ar-card" aria-labelledby="awHead">
      <h3 id="awHead">Cover while away</h3>
      <p class="muted" style="margin-top:-4px">Whoever covers is told each day what of the absent person's queue items are late.</p>
      <form id="awForm" class="ar-away">
        <label class="fld"><span>Who is away</span><select id="awWho"></select></label>
        <label class="fld"><span>Who covers</span><select id="awCover" required></select></label>
        <label class="fld"><span>First day</span><input type="date" id="awFrom" required></label>
        <label class="fld"><span>Last day</span><input type="date" id="awTo" required></label>
        <label class="fld"><span>Note (optional)</span><input type="text" id="awNote" maxlength="300"></label>
        <button class="btn btn-primary btn-sm" type="submit">Set cover</button>
      </form>
      <ul class="ar-awaylist" id="awList"></ul>
      <p class="muted tiny" id="awMsg" role="status" aria-live="polite"></p>
    </section>
  </main>

  <!-- ═══ People → Privacy requests (audit L6, lib/PrivacyRequests.php) ═══ -->
  <main class="studio-main" id="engageView" hidden>
    <div class="studio-head">
      <div><h1>Member messages</h1><p class="muted">Today’s affirmation, the weekly digest, the welcome series and broadcasts to lists (lib/Engage.php). One person writes and another approves, so nothing depends on one of you. Members choose what is sent to them, when, and how, in their portal. Every copy is written for its reader from what we know of them.</p></div>
    </div>
    <div id="engHealth" aria-live="polite"><p class="muted">Loading…</p></div>

    <section class="side-card eng-sec" aria-labelledby="engLevelsH">
      <h2 id="engLevelsH">How engaged members are</h2>
      <p class="muted tiny">From the last 90 days: clicks, replies, “I declare it”, reading Today, signing in and checking in at a centre. Opens are not counted. Quieter members get fewer messages, never none.</p>
      <div id="engLevels"></div>
      <div id="engLimits"></div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engTodayH">
      <h2 id="engTodayH">Today</h2>
      <div id="engToday"></div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engAlignH">
      <h2 id="engAlignH">Daily Alignment</h2>
      <p class="muted tiny">The next two weeks, with each day's theme. Every member with a focus gets a version for it: the library's version for that focus and the day's theme, or one written for the day once a second person approves it. Versions are written for a focus, never for a person.</p>
      <p class="muted tiny" id="engAlignAcks" aria-live="polite"></p>
      <div id="engAlignCal" aria-live="polite"></div>
      <div id="engAlignDay" hidden>
        <h3 class="tiny" id="engAlignDayH"></h3>
        <div id="engAlignList"></div>
        <form id="engAlignForm" class="eng-form">
          <div class="eng-row">
            <label class="fld"><span>Focus</span><select id="engAlignFocus"></select></label>
          </div>
          <label class="fld"><span>The version, first person</span><textarea id="engAlignBody" rows="3" maxlength="1200" required></textarea></label>
          <div class="eng-row">
            <label class="fld eng-wide"><span>Reflection question (optional)</span><input id="engAlignRefl" maxlength="400"></label>
            <label class="fld eng-wide"><span>Practical action (optional)</span><input id="engAlignAct" maxlength="400"></label>
          </div>
          <div class="eng-acts">
            <button type="submit" class="btn btn-primary btn-sm">Add version for approval</button>
            <button type="button" class="btn btn-outline btn-sm" id="engAlignDraft">Draft the missing versions with AI</button>
            <button type="button" class="btn btn-outline btn-sm" id="engAlignClose">Close day</button>
          </div>
        </form>
      </div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engAddH">
      <h2 id="engAddH">Write a declaration</h2>
      <form id="engAdd" class="eng-form">
        <label class="fld"><span>The declaration, first person</span><textarea id="engBody" rows="3" maxlength="1200" required placeholder="I am a builder of my community, and today I finish what I start."></textarea></label>
        <div class="eng-row">
          <label class="fld"><span>For the day</span><input type="date" id="engDay" aria-describedby="engDayH"></label>
          <label class="fld eng-wide"><span>Branded card (optional link)</span><input type="url" id="engCard" placeholder="https://… or /uploads/…"></label>
        </div>
        <p class="muted tiny" id="engDayH">Leave the day empty to add it to the reserve: approved declarations with no date, used when a day has nothing scheduled.</p>
        <button type="submit" class="btn btn-primary btn-sm">Add declaration for approval</button>
      </form>
      <div class="eng-row" style="margin-top:14px">
        <label class="fld eng-wide"><span>Theme for AI drafts (a season, a tenet, or your own words)</span><input id="engAiTheme" maxlength="200" placeholder="Harmattan, Diligence breeds excellence…"></label>
        <button type="button" class="btn btn-outline btn-sm" id="engAiDraft">Draft 5 with AI</button>
        <button type="button" class="btn btn-outline btn-sm" id="engFill">Fill two weeks from the library</button>
      </div>
      <p class="muted tiny">AI drafts and library picks are added as drafts: a second person still approves each one.</p>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engHgH" id="engHg" hidden>
      <h2 id="engHgH">Holiday gift</h2>
      <p class="muted tiny" id="engHgWhen"></p>
      <div id="engHgTotals"></div>
      <p class="eng-acts" style="margin:10px 0"><a class="btn btn-outline btn-sm" id="engHgExport" download>Download the list (CSV)</a></p>
      <div id="engHgList"></div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engCpH">
      <h2 id="engCpH">Campaigns</h2>
      <p class="muted tiny">A series of messages to one list, written whole by AI: each builds on the one before and gives one easy thing to do. Leave the goal empty to bring quiet members back. Every message becomes a broadcast below that you can edit, and nothing goes until a second person approves the campaign.</p>
      <form id="engCpForm" class="eng-form">
        <label class="fld"><span>Goal (optional, in your own words)</span><textarea id="engCpGoal" rows="2" maxlength="500" placeholder="Get members back to their centres before the year ends"></textarea></label>
        <div class="eng-row">
          <label class="fld"><span>To</span><select id="engCpList"></select></label>
          <label class="fld"><span>Messages</span><select id="engCpN"><option>3</option><option selected>4</option><option>5</option><option>6</option></select></label>
          <label class="fld"><span>Days apart</span><select id="engCpEvery"><option value="3">3</option><option value="5">5</option><option value="7" selected>7</option><option value="14">14</option></select></label>
          <label class="fld"><span>First day</span><input type="date" id="engCpDay" required></label>
          <label class="fld"><span>When in the day</span><select id="engCpTiming"><option value="best" selected>Each member’s best time</option><option value="fixed">The same time for everyone</option></select></label>
          <label class="fld"><span>Time (each member’s own; also for members with no history yet)</span><input type="time" id="engCpAt" value="10:00"></label>
          <label class="fld"><span>Stop sending to a member once they have</span><select id="engCpExit"><option value="click" selected>Clicked a link in it</option><option value="login">Signed in to the portal</option><option value="attend">Checked in at a centre</option><option value="none">Never: everyone gets every message</option></select></label>
        </div>
        <fieldset class="eng-ticks"><legend>Channels (the portal always gets it)</legend>
          <label><input type="checkbox" name="engCpCh" value="email" checked> Email</label>
          <label><input type="checkbox" name="engCpCh" value="sms"> SMS</label>
          <label><input type="checkbox" name="engCpCh" value="whatsapp"> WhatsApp</label>
        </fieldset>
        <div class="eng-acts"><button type="submit" class="btn btn-primary btn-sm" id="engCpGo">Draft the campaign with AI</button></div>
      </form>
      <div id="engCpList2" style="margin-top:16px"></div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engBcH">
      <h2 id="engBcH">Broadcasts</h2>
      <p class="muted tiny">A one-off message to a list. It goes at the time you pick in each member’s own time zone, never between quiet hours, and only on the channels each member chose. Placeholders: {first} {centre} {project} {months} {track}; {portal} for the link to the member’s portal (also in the Link box); and {year} for the member’s year in one line (15 December to 6 January). A line about the member is added to each copy.</p>
      <form id="engBcForm" class="eng-form">
        <div class="eng-row">
          <label class="fld eng-wide"><span>Start from a template</span><select id="engBcTpl"><option value="">Write my own</option></select></label>
          <button type="button" class="btn btn-outline btn-sm" id="engBcUseTpl">Fill the form from the template</button>
        </div>
        <div class="eng-row">
          <button type="button" class="btn btn-outline btn-sm" id="engBcSaveTpl">Save the form as a template</button>
          <button type="button" class="btn btn-outline btn-sm" id="engBcRetireTpl">Retire this template</button>
          <span class="muted tiny">Words in [square brackets] are for you to fill in; a broadcast cannot be saved until they are.</span>
        </div>
        <div id="engBcTplShow" class="eng-tpl-show" aria-live="polite" hidden></div>
        <script type="application/json" id="engBcTplData">{}</script><?php /* filled after sign-in (engage_tpl_list): this page is served before anyone signs in */ ?>
        <label class="fld"><span>Heading</span><input id="engBcTitle" maxlength="140" required placeholder="Summit seats are open, {first}"></label>
        <label class="fld"><span>Message</span><textarea id="engBcBody" rows="5" maxlength="4000" required></textarea></label>
        <div class="eng-row">
          <label class="fld"><span>AI rework</span><select id="engBcGoal"><option value="clearer">Clearer</option><option value="shorter">Shorter</option><option value="warmer">Warmer</option><option value="bolder">Bolder</option><option value="sms">Fit one SMS</option></select></label>
          <button type="button" class="btn btn-outline btn-sm" id="engBcRework">Suggest rewrites</button>
        </div>
        <div id="engBcOptions" aria-live="polite"></div>
        <label class="fld"><span>SMS and WhatsApp text (optional, shorter)</span><input id="engBcSms" maxlength="480"></label>
        <div class="eng-row">
          <label class="fld eng-wide"><span>Link (optional)</span><input id="engBcUrl" placeholder="{portal}, /summit/ or https://…"></label>
          <button type="button" class="btn btn-outline btn-sm" id="engBcPortal">Insert the portal link</button>
          <label class="fld"><span>Button</span><input id="engBcCta" maxlength="60" placeholder="See the details"></label>
        </div>
        <div class="eng-row">
          <label class="fld"><span>To</span><select id="engBcList"></select></label>
          <label class="fld"><span>Day</span><input type="date" id="engBcDay"></label>
          <label class="fld"><span>Time</span><input type="time" id="engBcAt" value="09:00"></label>
          <label class="fld"><span>Whose time</span><select id="engBcZone"><option value="member">Each member’s own</option><option value="best">Each member’s best time (the time above for members with no history)</option><option value="lagos">Lagos, for everyone at once</option></select></label>
          <button type="button" class="btn btn-outline btn-sm" id="engBcWhen">Suggest a time</button>
        </div>
        <p class="muted tiny" id="engBcWhy" role="status" aria-live="polite"></p>
        <fieldset class="eng-ticks"><legend>Channels (the portal always gets it)</legend>
          <label><input type="checkbox" name="engBcCh" value="email" checked> Email</label>
          <label><input type="checkbox" name="engBcCh" value="sms"> SMS</label>
          <label><input type="checkbox" name="engBcCh" value="whatsapp"> WhatsApp</label>
        </fieldset>
        <label class="eng-tick"><input type="checkbox" id="engBcPers" checked> Write each copy for its reader (AI, when switched on in System)</label>
        <div class="eng-acts"><button type="button" class="btn btn-outline btn-sm" id="engBcPreview">Preview the message</button><button type="submit" class="btn btn-primary btn-sm">Save broadcast for approval</button></div>
        <div id="engBcPrev" class="eng-prev" aria-live="polite" hidden></div>
      </form>
      <div id="engBcList2" style="margin-top:16px"></div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engListsH">
      <h2 id="engListsH">Lists</h2>
      <p class="muted tiny">Who a broadcast goes to. A list is rules (centre, level, engagement, Vanguards or volunteers, when they joined) plus people added or left out by member number. It is worked out again each time it is used.</p>
      <div id="engLists"></div>
      <form id="engAudForm" class="eng-form" style="margin-top:16px">
        <label class="fld"><span>Describe who the list is for</span><textarea id="engAudWords" rows="2" maxlength="400" placeholder="Members in Alimosho who checked in at a centre in November but not since, and have a phone"></textarea></label>
        <div class="eng-acts"><button type="submit" class="btn btn-primary btn-sm" id="engAudGo">Build list from description</button></div>
        <div id="engAudOut" aria-live="polite"></div>
      </form>
      <form id="engListForm" class="eng-form" style="margin-top:16px">
        <div class="eng-row">
          <label class="fld"><span>Name</span><input id="engLName" maxlength="80" required></label>
          <label class="fld eng-wide"><span>Centres (comma separated)</span><input id="engLCentres" placeholder="Alimosho, Ikeja"></label>
          <label class="fld"><span>Who</span><select id="engLWho"><option value="">Every member</option><option value="vanguards">NextGen Vanguards</option><option value="volunteers">Active volunteers</option><option value="gift_unclaimed">Has not claimed the holiday gift</option></select></label>
        </div>
        <fieldset class="eng-ticks"><legend>Engagement (none ticked: everyone)</legend><span id="engLEng"></span></fieldset>
        <div class="eng-row">
          <label class="fld"><span>Joined from</span><input type="date" id="engLFrom"></label>
          <label class="fld"><span>Joined to</span><input type="date" id="engLTo"></label>
          <label class="fld"><span>Checked in at a centre from</span><input type="date" id="engLAttFrom"></label>
          <label class="fld"><span>Checked in at a centre to</span><input type="date" id="engLAttTo"></label>
          <label class="fld"><span>No check-in since</span><input type="date" id="engLNoAtt"></label>
          <label class="fld"><span>Active since</span><input type="date" id="engLActive"></label>
          <label class="fld"><span>Quiet since</span><input type="date" id="engLQuiet"></label>
          <label class="fld"><span>Phone on record</span><select id="engLPhone"><option value="">Either</option><option value="yes">Has a phone</option><option value="no">No phone</option></select></label>
          <label class="fld"><span>Also include (member numbers)</span><input id="engLInc"></label>
          <label class="fld"><span>Leave out (member numbers)</span><input id="engLExc"></label>
        </div>
        <div class="eng-acts"><button type="submit" class="btn btn-primary btn-sm">Save list</button><button type="reset" class="btn btn-outline btn-sm">Start a new list</button></div>
      </form>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engSeasonH">
      <h2 id="engSeasonH">Seasons ahead</h2>
      <p class="muted tiny">The library chooses words for these seasons, and the emails take the season’s banner. Moving holidays (Ramadan, Eid, Easter) can be corrected in the library file once dates are announced.</p>
      <div id="engSeasons"></div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engDraftsH">
      <h2 id="engDraftsH">Waiting for a second person</h2>
      <div id="engDrafts"></div>
    </section>
    <section class="side-card eng-sec" aria-labelledby="engSchedH">
      <h2 id="engSchedH">Scheduled</h2>
      <div id="engSched"></div>
    </section>
    <section class="side-card eng-sec" aria-labelledby="engResH">
      <h2 id="engResH">Reserve</h2>
      <div id="engReserve"></div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engDigestH">
      <h2 id="engDigestH">This week’s digest</h2>
      <div id="engDigest"></div>
      <p><button type="button" class="btn btn-outline btn-sm" id="engAiDigest">Suggest the note with AI</button></p>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engChH">
      <h2 id="engChH">Channels</h2>
      <div id="engChannels"></div>
      <form id="engTest" class="eng-row" data-admin-only>
        <label class="fld"><span>Send a test by</span><select id="engTestCh"><option value="email">Email</option><option value="sms">SMS</option><option value="whatsapp">WhatsApp</option></select></label>
        <label class="fld eng-wide"><span>To</span><input id="engTestTo" placeholder="you@afrovanguard.org.ng or 0803 123 4567" required></label>
        <button type="submit" class="btn btn-outline btn-sm">Send test message</button>
      </form>
      <div data-admin-only>
        <p id="engTestOut" class="muted tiny" role="status" aria-live="polite"></p>
        <p><button type="button" class="btn btn-outline btn-sm" id="engWaReachBtn">Show who WhatsApp can reach</button> <button type="button" class="btn btn-outline btn-sm" id="engWaFailBtn">Show failed WhatsApp messages</button> <button type="button" class="btn btn-outline btn-sm" id="engWaUseBtn">Show this month’s WhatsApp use</button></p>
        <div id="engWaReach"></div>
        <div id="engWaFail"></div>
      </div>
      <div data-admin-only class="eng-meta">
        <h3 class="eng-meta-h">WhatsApp templates at Meta</h3>
        <p class="muted tiny">WhatsApp sends nothing until Meta approves a template. Send them all at once; ones already waiting or approved are not sent twice. Meta usually decides within a day.</p>
        <p><button type="button" class="btn btn-primary btn-sm" id="engMetaSend">Send all templates to Meta</button>
          <button type="button" class="btn btn-outline btn-sm" id="engMetaCheck">Check Meta’s decisions</button></p>
        <table class="eng-meta-t sui-table" aria-label="WhatsApp templates and Meta’s decision on each"><thead><tr><th scope="col">Template</th><th scope="col">Meta’s decision</th></tr></thead><tbody id="engMetaList"></tbody></table>
      </div>
    </section>

    <section class="side-card eng-sec" aria-labelledby="engMeasH">
      <h2 id="engMeasH">Last 30 days</h2>
      <div id="engMeasures"></div>
    </section>
  </main>


  <main class="studio-main" id="formguardView" hidden>
    <div class="studio-head">
      <div><h1>Form protection</h1><p class="muted">Every public form (contact, mentor sign-up, Diary subscribe and comments, birthday wishes, NGV applications, summit tickets) checks the block list, limits how often one IP or email can send, scores the text for spam and, when its keys are set, asks Cloudflare Turnstile. Blocked senders are told it worked, and nothing is sent. Doubtful submissions wait below. Safeguarding reports are never blocked.</p></div>
    </div>
    <section class="side-card eng-sec" aria-labelledby="fgStatsH"><h2 id="fgStatsH">Last 7 days</h2><div id="fgStats" aria-live="polite"><p class="muted">Loading…</p></div></section>
    <section class="side-card eng-sec" aria-labelledby="fgHeldH"><h2 id="fgHeldH">Held for a person to check</h2><div id="fgHeld"></div></section>
    <section class="side-card eng-sec" aria-labelledby="fgBlocksH"><h2 id="fgBlocksH">Blocked</h2>
      <form id="fgAdd" class="eng-row" style="margin-bottom:14px">
        <label class="fld"><span>Block</span><select id="fgKind"><option value="ip">IP or range (CIDR)</option><option value="email">Email</option><option value="domain">Email domain</option><option value="phone">Phone</option><option value="name">Name</option><option value="phrase">Phrase in the message</option><option value="country">Country (2 letters)</option></select></label>
        <label class="fld eng-wide"><span>Value</span><input id="fgValue" required maxlength="200" placeholder="102.89.34.7, 102.89.0.0/16, spam@example.com, example.com, NG…"></label>
        <label class="fld eng-wide"><span>Why (for the team)</span><input id="fgNote" maxlength="300"></label>
        <label class="fld"><span>Until (optional)</span><input type="date" id="fgUntil"></label>
        <button type="submit" class="btn btn-primary btn-sm">Add block</button>
      </form>
      <div id="fgBlocks"></div>
    </section>
    <section class="side-card eng-sec" aria-labelledby="fgRecentH"><h2 id="fgRecentH">Recent decisions</h2><p class="muted tiny">Kept 30 days, then deleted with their IP addresses.</p><div id="fgRecent"></div></section>
  </main>
  <main class="studio-main" id="privacyView" hidden>
    <div class="studio-head">
      <div><h1>Privacy requests</h1><p class="muted">Members asking for a copy of their data, a correction, or to be erased. The law gives a month from the request; each item is due in two weeks so there is time to spare. Members take their own copy from the portal at any time.</p></div>
      <label class="fld" style="margin:0"><span>Show</span><select id="privStatus"><option value="open">Open</option><option value="closed">Closed</option><option value="all">All</option></select></label>
    </div>
    <div id="privItems" class="priv-items" aria-live="polite"><p class="muted">Loading…</p></div>
    <details class="side-card" style="max-width:640px;margin-top:20px"><summary>Record a request a member made another way (letter, email, in person)</summary>
      <form id="privOpen" class="priv-open">
        <label class="fld"><span>Member id</span><input type="number" id="privUid" min="1" required></label>
        <label class="fld"><span>They asked for</span><select id="privKind"><option value="access">A copy of their data</option><option value="correct">A correction</option><option value="erase">Erasure</option></select></label>
        <label class="fld" style="flex-basis:100%"><span>What they asked, in their words</span><textarea id="privDetail" rows="3" maxlength="2000"></textarea></label>
        <button class="btn btn-primary btn-sm" type="submit">Record the request</button>
      </form>
      <p class="muted tiny" id="privMsg" role="status" aria-live="polite"></p>
    </details>
  </main>

  <!-- ACTIVITY (per-area admin audit trail + undo) -->
  <!-- ═══ Money → Donations (lib/Donations.php): the ledger and the donors ═══ -->
  <main class="studio-main" id="donationsView" hidden>
    <div class="studio-head">
      <div><h1>Donations</h1><p class="muted">Every gift, kept for good with the donor's real name — the public wall shows only those who asked to be on it.</p></div>
      <a class="btn btn-outline btn-sm" id="donExport" href="#" download>Export CSV</a>
    </div>
    <div class="att-counts" id="donSummary" aria-live="polite"></div>
    <div class="studio-subtabs" role="tablist" aria-label="Donations">
      <button class="subtab active" role="tab" aria-selected="true" data-don-tab="gifts">Gifts</button>
      <button class="subtab" role="tab" aria-selected="false" data-don-tab="donors">Donors</button>
    </div>
    <section class="don-pane" data-don-pane="gifts">
      <form class="don-filters" id="donFilters" role="search" autocomplete="off">
        <label class="fld"><span>Search</span><input type="search" id="donQ" placeholder="Name, email or reference"></label>
        <label class="fld"><span>Appeal</span><select id="donCampaign"><option value="">All appeals</option></select></label>
        <label class="fld"><span>Kind</span><select id="donType"><option value="">All kinds</option><option value="card">Card</option><option value="bank_static">Bank transfer</option><option value="bank_va">Virtual account</option><option value="inkind">In kind</option></select></label>
        <label class="fld"><span>From</span><input type="date" id="donFrom"></label>
        <label class="fld"><span>To</span><input type="date" id="donTo"></label>
        <input type="hidden" id="donEmail">
      </form>
      <p class="muted tiny" id="donCount" role="status" aria-live="polite"></p>
      <div class="att-table-wrap">
        <table class="att-table sui-table" aria-label="Donations">
          <caption class="sr-only">Gifts</caption>
          <thead><tr><th scope="col">Date</th><th scope="col">Donor</th><th scope="col">Amount</th><th scope="col">Appeal</th><th scope="col">Kind</th><th scope="col">Reference</th></tr></thead>
          <tbody id="donRows"><tr><td colspan="6" class="muted">Loading…</td></tr></tbody>
        </table>
      </div>
      <div class="don-pager"><button type="button" class="btn btn-outline btn-sm" id="donPrev">← Newer</button><button type="button" class="btn btn-outline btn-sm" id="donNext">Older →</button></div>
    </section>
    <section class="don-pane" data-don-pane="donors" hidden>
      <div class="don-segs" role="group" aria-label="Which donors">
        <button type="button" class="btn btn-outline btn-sm is-on" data-don-seg="all" aria-pressed="true">Everyone</button>
        <button type="button" class="btn btn-outline btn-sm" data-don-seg="lybunt" aria-pressed="false">Gave last year, not yet this year</button>
        <button type="button" class="btn btn-outline btn-sm" data-don-seg="new" aria-pressed="false">New this year</button>
        <button type="button" class="btn btn-outline btn-sm" data-don-seg="recurring" aria-pressed="false">Give regularly</button>
      </div>
      <div class="don-filters" role="search"><label class="fld"><span>Search donors</span><input type="search" id="donorQ" placeholder="Name or email"></label></div>
      <p class="muted tiny" id="donorCount" role="status" aria-live="polite"></p>
      <div class="att-table-wrap">
        <table class="att-table sui-table" aria-label="Donors">
          <caption class="sr-only">Donors</caption>
          <thead><tr><th scope="col">Donor</th><th scope="col">Gifts</th><th scope="col">Given in all</th><th scope="col">First gift</th><th scope="col">Latest gift</th><th scope="col"><span class="sr-only">Their gifts</span></th></tr></thead>
          <tbody id="donorRows"><tr><td colspan="6" class="muted">Loading…</td></tr></tbody>
        </table>
      </div>
    </section>
  </main>

  <!-- ═══ People → Attendance (lib/GateAttendance.php): a day's register, and the settings in their groups ═══ -->
  <main class="studio-main" id="attendanceView" hidden>
    <div class="studio-head">
      <div><h1>Gate attendance</h1><p class="muted">Who came in through the CACENTRE gate, and the rules it is judged by. NextGen Vanguard's own register is under NextGen Vanguard → Vanguard attendance.</p></div>
    </div>
    <div class="studio-subtabs" role="tablist" aria-label="Attendance">
      <button class="subtab active" role="tab" aria-selected="true" data-att-tab="day">The day</button>
      <button class="subtab" role="tab" aria-selected="false" data-att-tab="settings">Settings</button>
    </div>
    <section class="att-pane" data-att-pane="day">
      <div class="att-day-bar">
        <label class="fld att-day-pick"><span>Day</span><input type="date" id="attDay" /></label>
        <p class="muted tiny" id="attRule"></p>
      </div>
      <div class="att-counts" id="attCounts" aria-live="polite"></div>
      <div class="att-table-wrap">
        <table class="att-table sui-table" aria-label="Attendance">
          <caption class="sr-only">The day's register</caption>
          <thead><tr><th scope="col">Name</th><th scope="col">Status</th><th scope="col">In</th><th scope="col">Late by</th><th scope="col">Out</th><th scope="col">Centre</th></tr></thead>
          <tbody id="attRows"><tr><td colspan="6" class="muted">Loading…</td></tr></tbody>
        </table>
      </div>
      <h2 class="att-h">Expected and not in yet</h2>
      <p class="muted" id="attNotIn"></p>
    </section>
    <section class="att-pane" data-att-pane="settings" hidden>
      <form id="attSettings" novalidate>
        <div id="attGroups"><p class="muted">Loading…</p></div>
        <div class="mem-errors" id="attErrors" role="alert" hidden></div>
        <div class="editor-actions att-save"><button type="submit" class="btn btn-primary" id="attSave">Save attendance settings</button><span class="muted tiny" id="attSaved" role="status" aria-live="polite"></span></div>
      </form>
    </section>
  </main>

  <!-- Consoles of their own pages, one tab each (NextGen Vanguard, Appeals) — drawn from lib/StudioSections.php -->
  <!-- PRESENTATIONS (admin/panels.js, lib/PanelReview.php; runbook docs/academy/panel-presentations.md).
       The end-of-course presentation judged by an independent panel. Admin and above. -->
  <main class="studio-main" id="panelsView" hidden>
    <div class="studio-head">
      <div><h1>Presentations</h1><p class="muted">The end-of-course presentation, judged by an independent panel. Turn it on per course, schedule sessions, form each panel, book learners, decide conflicts, then agree and release results. A course with the presentation off issues certificates as it always has. Every change is logged.</p></div>
    </div>
    <div id="pnList"><div id="pnOverview" aria-live="polite"></div></div>
    <div id="pnCourse" hidden aria-live="polite"></div>
  </main>

  <!-- LEARNERS & CERTIFICATES (admin/learners.js, lib/AcademyPeople.php, lib/CertRegister.php;
       runbook docs/academy/people-and-certificates.md). Admin and above. -->
  <main class="studio-main" id="learnersView" hidden>
    <div class="studio-head">
      <div><h1>Learners &amp; certificates</h1><p class="muted">Everybody with an Academy account or a membership, in one list, with their progress — and every certificate the Academy has issued. Opening a person's record and exporting are logged.</p></div>
    </div>
    <div class="studio-subtabs" role="tablist" aria-label="Learners and certificates">
      <button class="subtab active" type="button" role="tab" aria-selected="true" aria-controls="lrnPanePeople" id="lrnTabPeople" data-lrn-tab="people">People</button>
      <button class="subtab" type="button" role="tab" aria-selected="false" aria-controls="lrnPaneCerts" id="lrnTabCerts" data-lrn-tab="certs">Certificate register</button>
    </div>

    <section id="lrnPanePeople" role="tabpanel" aria-labelledby="lrnTabPeople" data-lrn-pane="people">
      <form class="lrn-filters" id="lrnFilters" role="search" aria-label="Find a learner">
        <label class="lrn-f lrn-f--q"><span>Search</span><input type="search" name="q" id="lrnQ" placeholder="Name or email" autocomplete="off" /></label>
        <label class="lrn-f"><span>Academy role</span><select name="role" id="lrnRole"><option value="">Any role</option></select></label>
        <label class="lrn-f"><span>Membership</span><select name="member" id="lrnMember"><option value="">Members or not</option><option value="member">Members</option><option value="non">Not members</option></select></label>
        <label class="lrn-f"><span>Course</span><select name="course" id="lrnCourse"><option value="">Any course</option></select></label>
        <label class="lrn-f"><span>Status</span><select name="status" id="lrnStatus"><option value="">Any status</option><option value="in_progress">In progress (active in 14 days)</option><option value="stalled">Stalled (nothing for 14+ days)</option><option value="not_started">Enrolled, not started</option><option value="completed">Completed</option></select></label>
        <label class="lrn-f"><span>Order</span><select name="sort" id="lrnSort"><option value="name">Name</option><option value="last_activity">Last activity</option><option value="enrolled">Courses enrolled</option><option value="completed">Courses completed</option><option value="certs">Certificates</option><option value="joined">Joined</option><option value="email">Email</option><option value="role">Role</option></select></label>
        <label class="lrn-f"><span>Direction</span><select name="dir" id="lrnDir"><option value="asc">Ascending</option><option value="desc">Descending</option></select></label>
        <div class="lrn-f lrn-f--btns"><button class="btn btn-primary btn-sm" type="submit">Apply</button><a class="btn btn-outline btn-sm" id="lrnExport" href="#">Export these as CSV</a></div>
      </form>
      <p class="muted tiny" id="lrnCount" aria-live="polite"></p>
      <div class="att-table-wrap"><table class="att-table lrn-table sui-table" id="lrnTable" aria-label="Learners">
        <caption class="sr-only">Learners and members</caption>
        <thead><tr><th scope="col">Name</th><th scope="col">Email</th><th scope="col">Membership</th><th scope="col">Academy role</th><th scope="col">Enrolled / in progress / completed</th><th scope="col">Last activity</th><th scope="col">Certificates</th></tr></thead>
        <tbody id="lrnRows"><tr><td colspan="7" class="muted">Loading…</td></tr></tbody>
      </table></div>
      <nav class="lrn-pager" id="lrnPager" aria-label="Pages of learners"></nav>
    </section>

    <section id="lrnPaneCerts" role="tabpanel" aria-labelledby="lrnTabCerts" data-lrn-pane="certs" hidden>
      <form class="lrn-filters" id="cregFilters" role="search" aria-label="Find a certificate">
        <label class="lrn-f lrn-f--q"><span>Search</span><input type="search" name="q" placeholder="Learner, email or serial" autocomplete="off" /></label>
        <label class="lrn-f"><span>Course</span><select name="course" id="cregCourse"><option value="">Any course</option></select></label>
        <label class="lrn-f"><span>Status</span><select name="status"><option value="">Valid or revoked</option><option value="valid">Valid</option><option value="revoked">Revoked</option></select></label>
        <label class="lrn-f"><span>Issued from</span><input type="date" name="from" /></label>
        <label class="lrn-f"><span>Issued to</span><input type="date" name="to" /></label>
        <div class="lrn-f lrn-f--btns"><button class="btn btn-primary btn-sm" type="submit">Apply</button><button class="btn btn-outline btn-sm" type="button" id="cregIssueBtn">Issue a certificate</button></div>
      </form>
      <p class="muted tiny" id="cregCount" aria-live="polite"></p>
      <div class="att-table-wrap"><table class="att-table lrn-table sui-table" aria-label="Course registrations">
        <caption class="sr-only">Certificate register</caption>
        <thead><tr><th scope="col">Serial</th><th scope="col">Learner</th><th scope="col">Course</th><th scope="col">Issued</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
        <tbody id="cregRows"><tr><td colspan="6" class="muted">Loading…</td></tr></tbody>
      </table></div>
      <nav class="lrn-pager" id="cregPager" aria-label="Pages of certificates"></nav>
      <h2 class="lrn-h2">Recent changes to certificates</h2>
      <ol class="lrn-trail" id="cregTrail"></ol>
    </section>

    <!-- One person's record -->
    <div class="modal-backdrop" id="lrnDrawer" hidden>
      <div class="modal-box lrn-drawer" role="dialog" aria-modal="true" aria-labelledby="lrnDTitle">
        <div class="modal-top"><h2 id="lrnDTitle">Learner</h2><button class="btn btn-outline btn-sm" type="button" id="lrnDClose" aria-label="Close">✕</button></div>
        <div class="modal-body" id="lrnDBody"></div>
      </div>
    </div>

    <!-- A reason (and, where it applies, a name or an override) before any change to a certificate -->
    <dialog class="lrn-dialog" id="lrnAsk" aria-labelledby="lrnAskTitle">
      <form method="dialog" id="lrnAskForm">
        <h2 id="lrnAskTitle">Reason</h2>
        <p class="muted" id="lrnAskText"></p>
        <div id="lrnAskIssue" hidden>
          <label class="fld"><span>Learner's email</span><input type="email" id="lrnAskEmail" autocomplete="off" /></label>
          <label class="fld"><span>Course</span><select id="lrnAskCourse"></select></label>
        </div>
        <label class="fld" id="lrnAskKindWrap" hidden><span>What the exception lifts</span><select id="lrnAskKind"><?php require_once dirname(__DIR__) . '/lib/CourseRules.php'; foreach (CourseRules::EXCEPTIONS as $exK => $exL): ?><option value="<?= htmlspecialchars($exK, ENT_QUOTES) ?>"><?= htmlspecialchars($exL, ENT_QUOTES) ?></option><?php endforeach; ?></select></label>
        <label class="fld" id="lrnAskNameWrap" hidden><span>Name to print</span><input id="lrnAskName" maxlength="120" autocomplete="off" /></label>
        <label class="fld"><span id="lrnAskReasonLabel">Reason (staff only, never shown publicly)</span><textarea id="lrnAskReason" rows="3" maxlength="1000" required></textarea></label>
        <div id="lrnAskOverride" hidden>
          <label class="lrn-check"><input type="checkbox" id="lrnAskOv" /> Issue even though the requirements are not met (admin override)</label>
          <label class="fld" id="lrnAskOvWrap" hidden><span>Why the override is justified</span><textarea id="lrnAskOvReason" rows="2" maxlength="1000"></textarea></label>
        </div>
        <p class="lrn-err" id="lrnAskErr" role="alert" hidden></p>
        <div class="lrn-dialog-f"><button class="btn btn-outline btn-sm" value="cancel" type="button" id="lrnAskCancel">Go back</button><button class="btn btn-primary btn-sm" type="submit" id="lrnAskGo">Confirm</button></div>
      </form>
    </dialog>
  </main>

<?= StudioSections::frameViewsHtml() ?>
  <!-- ═══ Money → Bank transfers (lib/BankGifts.php): one admin records, another verifies ═══ -->
  <!-- RECONCILE & REPORTS (Money trust · audit L5): unapplied money, the Paystack sweep, packs, NGV exports -->
  <main class="studio-main" id="financeView" hidden>
    <div class="studio-head">
      <div><h1>Reconcile &amp; reports</h1><p class="muted">Money that arrived and was not applied, closed one by one with a reason; the monthly finance pack and the quarterly board pack; NGV files to take away.</p></div>
      <button class="btn btn-outline btn-sm" id="finRefresh" type="button">Refresh</button>
    </div>
    <section class="fin-block" aria-labelledby="finUnH">
      <div class="fin-head"><h2 id="finUnH">Money not applied</h2>
        <div class="fin-tools">
          <select id="finStatus" aria-label="Show"><option value="open">Open</option><option value="resolved">Resolved</option><option value="all">All</option></select>
          <button class="btn btn-outline btn-sm" id="finSweep" type="button">Check Paystack now</button>
        </div></div>
      <p class="muted tiny" id="finSwept"></p>
      <div id="finItems"><p class="muted">Loading…</p></div>
    </section>
    <section class="fin-block" aria-labelledby="finPkH">
      <h2 id="finPkH">Finance and board packs</h2>
      <p class="muted tiny">Made automatically after each month (finance) and quarter (board) ends. Every figure is counted from the records; a figure that could not be counted says so.</p>
      <form class="fin-make" id="finMake">
        <label class="fld"><span>Pack</span><select id="finKind"><option value="finance">Finance (a month)</option><option value="board">Board (a quarter)</option></select></label>
        <label class="fld"><span>Period</span><input id="finPeriod" placeholder="2026-11 or 2026-Q4" pattern="\d{4}-(0[1-9]|1[0-2]|Q[1-4])" required /></label>
        <button class="btn btn-primary btn-sm" type="submit">Make or remake</button>
      </form>
      <div id="finPacks"></div>
    </section>
    <section class="fin-block" aria-labelledby="finExH">
      <h2 id="finExH">NextGen Vanguard files</h2>
      <form class="fin-make" id="finExport">
        <label class="fld"><span>From</span><input type="date" id="finExFrom" /></label>
        <label class="fld"><span>To</span><input type="date" id="finExTo" /></label>
      </form>
      <div class="fin-tools" id="finExLinks"></div>
    </section>
  </main>

  <main class="studio-main" id="giftsView" hidden>
    <div class="studio-head">
      <div><h1>Bank transfers</h1><p class="muted">A gift paid into the bank account. Record what the statement shows; a different admin checks it against the statement, and only then is it counted and the donor receipted.</p></div>
      <button class="btn btn-outline btn-sm" id="giftsRefresh">Refresh</button>
    </div>
    <div class="mem-dash">
      <div class="side-card">
        <h3>Record a transfer</h3>
        <form id="giftForm" autocomplete="off" novalidate>
          <label class="fld"><span>Donor's name (as on the statement)</span><input id="gf_name" maxlength="100" required></label>
          <label class="fld"><span>Email for the receipt</span><input id="gf_email" type="email" maxlength="191" required></label>
          <label class="fld"><span>Amount (₦)</span><input id="gf_amount" inputmode="decimal" maxlength="12" required></label>
          <label class="fld"><span>Appeal</span><select id="gf_campaign"></select></label>
          <label class="fld"><span>Bank reference</span><input id="gf_ref" maxlength="80" required></label>
          <label class="fld"><span>Date it arrived</span><input id="gf_paid" type="date" required></label>
          <label class="fld"><span>How often</span><select id="gf_freq"><option>One-time</option><option>Monthly</option><option>Annual</option></select></label>
          <label class="mem-check"><input type="checkbox" id="gf_listed"> <span>The donor asked to be named on the donor wall</span></label>
          <label class="fld"><span>Note for the checker (not sent to the donor)</span><input id="gf_note" maxlength="500"></label>
          <div class="mem-errors" id="gf_errors" role="alert" hidden></div>
          <div class="editor-actions"><button type="submit" class="btn btn-primary btn-sm" id="gf_save">Record — for another admin to verify</button></div>
        </form>
      </div>
      <div class="side-card">
        <h3>Transfers</h3>
        <p class="muted tiny">You cannot verify a transfer you recorded. Check each against the bank statement before you press Verify: that is the moment it is counted and the donor is emailed a receipt.</p>
        <div class="mem-filters"><select id="giftsStatus" aria-label="Which transfers"><option value="pending">Waiting to be verified</option><option value="verified">Verified</option><option value="rejected">Rejected</option><option value="all">All</option></select></div>
        <p class="sr-only" id="giftsCount" role="status" aria-live="polite"></p>
        <div class="entry-list" id="giftsList" aria-live="polite"></div>
      </div>
    </div>
  </main>

  <main class="studio-main" id="activityView" hidden>
    <div class="studio-head">
      <div><h1>Activity</h1><p class="muted">Every admin action, by area — with one-click undo on reversible ones. Each row is chained to the one before it, so a changed or deleted row shows.</p></div>
      <div class="act-tools">
        <button class="btn btn-outline btn-sm" id="actVerify" type="button">Check integrity</button>
        <a class="btn btn-outline btn-sm" id="actExport" href="api.php?action=audit_export" hidden>Export CSV</a>
        <button class="btn btn-outline btn-sm" id="actRefresh">Refresh</button>
      </div>
    </div>
    <p class="act-verify" id="actVerifyOut" role="status" aria-live="polite" hidden></p>
    <form class="act-search" id="actSearch">
      <label class="fld"><span>Who</span><input id="actWho" placeholder="email or part of it" /></label>
      <label class="fld"><span>On what</span><input id="actTarget" placeholder="member, slug, #id…" /></label>
      <label class="fld"><span>Words</span><input id="actQ" placeholder="in the detail" /></label>
      <label class="fld"><span>From</span><input id="actFrom" type="date" /></label>
      <label class="fld"><span>To</span><input id="actTo" type="date" /></label>
      <button class="btn btn-primary btn-sm" type="submit">Search</button>
      <button class="btn btn-outline btn-sm" type="reset" id="actClear">Clear filters</button>
    </form>
    <p class="muted tiny" id="actTotal"></p>
    <div class="act-areas" id="actAreas"></div>
    <div class="act-list" id="actList"></div>
  </main>

  <!-- RULES & AI (superadmin · the accountability constitution, as data) -->
  <!-- ═══ AI Ops — is the machinery running, and what is it costing ═══ -->
  <main class="studio-main" id="aiopsView" hidden>
    <div class="studio-head">
      <div>
        <h1>AI Ops</h1>
        <p class="muted">Everything the AI layer does runs on a schedule nobody watches. A dead scheduler and a quiet week look identical from the outside — this page is where they stop looking identical.</p>
      </div>
      <div class="ops-head-actions">
        <select id="opsDays" class="input input-sm" aria-label="Window">
          <option value="1">Last 24 hours</option>
          <option value="7" selected>Last 7 days</option>
          <option value="30">Last 30 days</option>
        </select>
        <button class="btn btn-outline btn-sm" id="opsRefresh">Refresh</button>
        <button class="btn btn-primary btn-sm" id="opsRunCron" title="Run the same self-limiting sweeps the scheduler runs">Run tasks now</button>
      </div>
    </div>

    <!-- Alerts first, and nothing else when there are none. Same principle as
         the leadership brief: manage exceptions, do not read a directory. -->
    <div id="opsAlerts"></div>

    <section class="ops-sec">
      <h2>The scheduler</h2>
      <p class="muted" id="opsTickLine">Loading…</p>
      <div class="tablewrap"><table class="tbl sui-table" id="opsRungs" aria-label="Scheduled jobs and when each last ran"><thead><tr>
        <th>Task</th><th>Last run</th><th>Outcome</th><th>What it did</th>
      </tr></thead><tbody></tbody></table></div>
    </section>

    <section class="ops-sec">
      <h2>Routing</h2>
      <p class="muted">Which model answers which kind of work. Edit the order in <button type="button" class="linklike" data-go="rules">Rules &amp; AI</button> — a provider with no key is skipped, so listing one costs nothing.</p>
      <div id="opsRoutes"></div>
    </section>

    <section class="ops-sec">
      <h2>Providers</h2>
      <div class="tablewrap"><table class="tbl sui-table" id="opsProviders" aria-label="AI providers"><thead><tr>
        <th>Provider</th><th>Model</th><th>State</th><th class="num">Calls</th><th class="num">Failed</th><th class="num">Avg</th><th class="num">Tokens</th>
      </tr></thead><tbody></tbody></table></div>
      <p class="caption">Tokens, not money: converting one to the other needs a per-model price list that changes without notice, and a confident wrong figure is worse than the number we actually know.</p>
    </section>

    <section class="ops-sec">
      <h2>What it produced</h2>
      <div class="ops-grid" id="opsPipeline"></div>
    </section>

    <section class="ops-sec" id="opsErrSec" hidden>
      <h2>Recent failures</h2>
      <div class="tablewrap"><table class="tbl sui-table" id="opsErrors" aria-label="Recent failures"><thead><tr>
        <th>When</th><th>Provider</th><th>Job</th><th>Error</th>
      </tr></thead><tbody></tbody></table></div>
    </section>
  </main>

  <main class="studio-main" id="rulesView" hidden>
    <div class="studio-head">
      <div><h1>Rules &amp; AI</h1><p class="muted">The thresholds the accountability engine obeys, the knowledge the assistants are fed, and the instructions they follow. Afrovanguard defines these — the AI only enforces them.</p></div>
      <button class="btn btn-outline btn-sm" id="rulesRefresh">Refresh</button>
    </div>

    <div class="rules-tabs">
      <button class="rt-tab" data-rt="setup">Setup</button>
      <button class="rt-tab active" data-rt="rules">Rules</button>
      <button class="rt-tab" data-rt="kb">Knowledge</button>
      <button class="rt-tab" data-rt="prompts">Prompts</button>
      <button class="rt-tab" data-rt="lab">Test the AI</button>
      <button class="rt-tab" data-rt="chat">Talk to the AI</button>
      <button class="rt-tab" data-rt="props">Proposals<span class="tab-badge" id="propBadge" hidden></span></button>
    </div>

    <!-- Setup — provider credentials, editable here instead of in a file -->
    <section class="rt-pane" id="rtSetup" hidden>
      <div class="studio-head">
        <div><h2>Setup</h2><p class="muted">Connect the AI, email (the Google Apps Script mail road), the meeting notetaker and web search. Keys are encrypted before they are stored and are never shown again — you will only ever see the last few characters.</p></div>
        <button class="btn btn-outline btn-sm" id="setupRefresh">Refresh</button>
      </div>
      <p class="muted">The Chrome Meeting Recorder is published and installed from its own page: <a href="/admin/recorder.php">Meeting Recorder →</a> (superadmins).</p>
      <div class="setup-warn" id="setupCrypto" hidden></div>
      <div class="setup-tests" id="setupTests"></div>
      <div id="setupGroups"><p class="muted">Loading…</p></div>
      <div class="rules-foot">
        <button class="btn btn-primary btn-sm" id="setupSave">Save setup</button>
        <span class="muted" id="setupMsg"></span>
      </div>
    </section>

    <!-- Rules -->
    <section class="rt-pane" id="rtRules">
      <div class="rules-warn" id="rulesConflicts" hidden></div>
      <div id="rulesGroups"></div>
      <div class="rules-foot">
        <button class="btn btn-primary btn-sm" id="rulesSave">Save rules</button>
        <button class="btn btn-outline btn-sm" id="rulesResetAll">Reset all to defaults</button>
        <span class="muted" id="rulesVer"></span>
      </div>
    </section>

    <!-- Knowledge base -->
    <section class="rt-pane" id="rtKb" hidden>
      <div class="studio-head">
        <div><h2>Knowledge</h2><p class="muted">What the assistants should know that no table can tell them. Entries are fed to the AI by scope, highest priority first.</p></div>
        <button class="btn btn-primary btn-sm" id="kbNew">New entry</button>
      </div>
      <div id="kbList"></div>
      <div class="kb-edit" id="kbEdit" hidden>
        <input type="hidden" id="kb_id" value="0" />
        <label class="fld"><span>Title</span><input id="kb_title" maxlength="200" placeholder="e.g. What we mean by an incorruptible lifestyle" /></label>
        <label class="fld"><span>Body</span><textarea id="kb_body" rows="7" maxlength="4000" placeholder="Write it as guidance the assistant should follow."></textarea></label>
        <div class="fld-row">
          <label class="fld"><span>Scope</span><select id="kb_scope"></select></label>
          <label class="fld"><span>Priority (0–100)</span><input id="kb_priority" type="number" min="0" max="100" step="1" value="50" /></label>
          <label class="fld fld-check"><input id="kb_active" type="checkbox" checked /><span>Active</span></label>
        </div>
        <div class="rules-foot">
          <button class="btn btn-primary btn-sm" id="kbSave">Save entry</button>
          <button class="btn btn-outline btn-sm" id="kbCancel">Stop editing</button>
        </div>
      </div>
    </section>

    <!-- Prompts -->
    <section class="rt-pane" id="rtPrompts" hidden>
      <div class="studio-head">
        <div><h2>Prompts</h2><p class="muted">The instructions each AI job follows. The live rules and knowledge are appended automatically, so you never have to restate them here.</p></div>
      </div>
      <div id="promptList"></div>
    </section>

    <!-- Test the AI — exercise every capability without waiting for a real meeting -->
    <section class="rt-pane" id="rtLab" hidden>
      <div class="studio-head">
        <div><h2>Test the AI</h2><p class="muted">Run any AI job on demand and see the exact prompt it was given, what it replied, and which tools it used. Nothing here is saved — except a proposal, which still needs your approval.</p></div>
      </div>
      <div class="lab-status" id="labStatus"></div>
      <div class="lab-grid">
        <div class="lab-pick" id="labPick"></div>
        <div class="lab-run">
          <div id="labForm"></div>
          <div class="rules-foot">
            <button class="btn btn-primary btn-sm" id="labGo">Run</button>
            <button class="btn btn-outline btn-sm" id="labSample">Use the sample</button>
            <span class="muted" id="labMsg"></span>
          </div>
          <div id="labOut"></div>
        </div>
      </div>
    </section>

    <!-- Talk to the AI — it can look things up, and propose changes to itself -->
    <section class="rt-pane" id="rtChat" hidden>
      <div class="studio-head">
        <div><h2>Talk to the AI</h2><p class="muted">Ask about a member, a pairing or a rule and it will look the answer up rather than guess. Teach it something and it can propose a doctrine entry, a threshold or a prompt rewrite — always for you to approve.</p></div>
        <button class="btn btn-outline btn-sm" id="chatClear">Clear the chat</button>
      </div>
      <div class="chat-caps" id="chatCaps"></div>
      <div class="chat-log" id="chatLog"></div>
      <form class="chat-bar" id="chatForm" autocomplete="off">
        <input id="chatInput" type="text" placeholder="e.g. Which pairings have gone quiet, and what should happen about it?" />
        <button class="btn btn-primary btn-sm" type="submit" id="chatSend">Ask the AI</button>
      </form>
      <p class="muted tiny">The assistant recommends; it never changes anything on its own. Anything it proposes waits in <b>Proposals</b> for you.</p>
    </section>

    <!-- Proposals — the only route from an AI suggestion to live configuration -->
    <section class="rt-pane" id="rtProps" hidden>
      <div class="studio-head">
        <div><h2>Proposals</h2><p class="muted">Changes the AI has suggested to its own rules, knowledge or prompts. Nothing here is in effect until you approve it.</p></div>
        <div class="editor-actions">
          <select id="propFilter" class="mem-role"><option value="pending">Pending</option><option value="applied">Approved</option><option value="rejected">Rejected</option><option value="all">All</option></select>
        </div>
      </div>
      <div id="propList"></div>
    </section>
  </main>

  <!-- DATABASE (superadmin · SQLite → MySQL/Postgres migration, no SSH) -->
  <main class="studio-main" id="databaseView" hidden>
    <div class="studio-head">
      <div><h1>Database</h1><p class="muted">Move the site from the bundled SQLite file to MySQL or PostgreSQL, with no SSH or terminal: copy the data, check every table matches, then switch the site over. You can switch back.</p></div>
      <button class="btn btn-outline btn-sm" id="dbRefresh">Refresh</button>
    </div>

    <div class="db-grid">
      <div class="side-card">
        <h3>Current database</h3>
        <div class="db-status" id="dbStatus"><p class="muted">Loading…</p></div>
      </div>

      <div class="side-card">
        <h3>Migrate to a new database</h3>
        <p class="muted" style="margin-top:-4px">Create an empty MySQL/PostgreSQL database in cPanel first, then enter its details below. Go in order: <b>Test connection</b> → <b>Dry run</b> → <b>Copy the data</b> → <b>Switch the site</b>. The copy runs in slices and remembers where it got to: if it stops, press <b>Copy the data</b> again and it carries on. Keep the tab open while it runs.</p>
        <p class="muted tiny">Copying changes nothing on the live site. Switching does: it is offered once every table matches.</p>
        <form id="dbForm" class="db-form" autocomplete="off">
          <div class="db-row3">
            <label class="fld"><span>Type</span><select id="db_driver"><option value="mysql">MySQL / MariaDB</option><option value="pgsql">PostgreSQL</option></select></label>
            <label class="fld"><span>Host</span><input id="db_host" placeholder="localhost" /></label>
            <label class="fld"><span>Port</span><input id="db_port" placeholder="3306" /></label>
          </div>
          <div class="db-row3">
            <label class="fld"><span>Database name</span><input id="db_name" placeholder="cpaneluser_afrovanguard" /></label>
            <label class="fld"><span>Username</span><input id="db_user" placeholder="cpaneluser_dbuser" /></label>
            <label class="fld"><span>Password</span><input id="db_pass" type="password" /></label>
          </div>
          <div class="db-opts">
            <label class="fld checkbox"><input type="checkbox" id="db_apply" checked /> <span>Create the tables first (apply schema)</span></label>
            <label class="fld checkbox"><input type="checkbox" id="db_truncate" /> <span>Replace target tables if they already hold data</span></label>
          </div>
          <div class="editor-actions" style="margin-top:6px">
            <button type="button" class="btn btn-outline" id="dbTestBtn">Test connection</button>
            <button type="button" class="btn btn-outline" id="dbDryBtn">Dry run</button>
            <button type="button" class="btn btn-primary" id="dbMigrateBtn">Copy the data</button>
          </div>
          <p class="db-msg" id="dbMsg" role="status" aria-live="polite"></p>
        </form>
      </div>
    </div>

    <div class="side-card db-result" id="dbResult" hidden>
      <h3>Result</h3>
      <div id="dbReport"></div>
      <!-- Switch: offered once every table matches (lib/DbSwitch.php). -->
      <div class="db-switch" id="dbSwitchWrap" hidden>
        <h4>Switch the site to this database</h4>
        <p class="muted">Every table matches. Switching copies anything added to the site since the copy finished, checks every table again, then runs the site on the new database. Do it now, straight after copying: edits made to existing records between the copy and the switch are not carried across.</p>
        <p class="muted tiny">Nothing is deleted. The SQLite file stays as it is, and <b>Switch back</b> returns the site to it.</p>
        <button type="button" class="btn btn-primary" id="dbSwitchBtn">Switch the site now</button>
        <p class="db-msg" id="dbSwitchMsg" role="status" aria-live="polite"></p>
      </div>
      <div id="dbEnvWrap" hidden>
        <p class="muted" style="margin:10px 0 6px">This host does not let the site save its own settings, so it cannot switch itself. Add these lines to your <code>.env</code> (set <code>AV_DB_PASS</code> to the real password), then reload the site. <code>AV_DB_STRICT=1</code> makes an unreachable database an error rather than a silent fall back to the old SQLite file:</p>
        <pre class="db-env" id="dbEnv"></pre>
      </div>
      <details style="margin-top:10px"><summary class="muted">Migration log</summary><pre class="db-log" id="dbLog"></pre></details>
    </div>
  </main>

  <!-- SITE: one workspace for everything the website lets staff edit — the
       homepage hero, every page, the site details (lib/Cms.php, admin/site.js).
       Draft → send for review → publish now or on a schedule; every save and
       publish is a version that can be compared and put back. -->
  <main class="studio-main" id="siteView" hidden>
    <div class="studio-head">
      <div><h1>Site</h1><p class="muted">Everything on the public website you can change: the homepage hero, the words, links and pictures on every page, and the details every page shares. Nothing changes for visitors until it is published.</p></div>
    </div>
    <div class="cms-pages">
      <nav class="cms-plist" aria-label="Site content">
        <ul id="siteTree"><li class="muted">Loading…</li></ul>
      </nav>
      <div class="cms-pedit">
        <section class="cms-pane" id="paneOverview" aria-labelledby="ovTitle">
          <h2 class="cms-ptitle" id="ovTitle">Overview</h2>
          <p class="cms-msg" id="ovMsg" role="alert" hidden></p>
          <div class="cms-ovgroups" id="ovGroups"></div>
        </section>

        <section class="cms-pane" id="paneDoc" hidden aria-labelledby="docTitle">
          <div class="cms-docbar">
            <div class="cms-docid">
              <h2 class="cms-ptitle" id="docTitle"></h2>
              <a class="cms-plive" id="docLive" href="/" target="_blank" rel="noopener">Open the live page ↗</a>
            </div>
            <div class="cms-actions" role="group" aria-label="Draft and publishing">
              <span class="cms-state" id="docState" role="status" aria-live="polite"></span>
              <a class="btn btn-outline btn-sm" id="docPreview" href="/admin/preview.php" target="_blank" rel="noopener">Preview the draft</a>
              <button class="btn btn-outline btn-sm" id="docHistoryBtn" type="button" aria-pressed="false" aria-controls="docRevs">History</button>
              <button class="btn btn-outline btn-sm" id="docDiscard" type="button">Discard draft</button>
              <button class="btn btn-outline btn-sm" id="docSave" type="button">Save draft</button>
              <button class="btn btn-outline btn-sm" id="wfReject" type="button" hidden>Send back</button>
              <button class="btn btn-outline btn-sm" id="wfUnschedule" type="button" hidden>Cancel schedule</button>
              <button class="btn btn-outline btn-sm" id="wfSchedule" type="button" hidden>Schedule…</button>
              <button class="btn btn-primary btn-sm" id="wfSubmit" type="button" hidden>Send for review</button>
              <button class="btn btn-primary btn-sm" id="wfPublish" type="button" hidden>Publish</button>
            </div>
          </div>
          <p class="cms-note" id="docNote" role="status" hidden></p>
          <p class="cms-msg" id="docMsg" role="alert" hidden></p>
          <div class="cms-docgrid">
            <div class="cms-col">
              <div id="edHero" hidden>
        <section class="side-card">
          <h3>What the top of the page shows</h3>
          <div class="cms-seg" role="radiogroup" aria-label="Hero type">
            <label><input type="radio" name="homeMode" value="carousel"> <span>Carousel of stories</span></label>
            <label><input type="radio" name="homeMode" value="video"> <span>One video</span></label>
          </div>
        </section>
        <section class="side-card" id="homeCarousel">
          <div class="cms-card-h"><h3>Slides</h3>
            <label class="cms-inline">Each slide shows for
              <select id="homeInterval" aria-label="Seconds per slide"></select></label>
          </div>
          <ol class="cms-slides" id="homeSlides"></ol>
          <button class="btn btn-outline btn-sm" id="homeAddSlide" type="button">+ Add a slide</button>
        </section>
        <section class="side-card" id="homeVideo" hidden>
          <h3>The video</h3>
          <div class="cms-pickrow">
            <div class="cms-pick" id="homeVideoPick"></div>
            <div class="cms-pick" id="homePosterPick"></div>
          </div>
          <label class="fld"><span>Small line above the headline</span><input id="hv_eyebrow" maxlength="80"></label>
          <label class="fld"><span>Headline</span><input id="hv_title" maxlength="120"></label>
          <label class="fld"><span>Sentence under it</span><textarea id="hv_sub" rows="2" maxlength="240"></textarea></label>
          <label class="fld"><span>Where it links to</span><input id="hv_href" placeholder="/about.html" maxlength="300"></label>
          <p class="muted tiny">The video plays muted, on a loop, behind the headline. Visitors who prefer less motion see the poster instead. MP4 (H.264) plays everywhere; keep it under 30 seconds and about 20 MB.</p>
        </section>
              </div>

              <div id="edPage" hidden>
                <section class="side-card" id="pageSeo">
                <h3>In search and when shared</h3>
                <label class="fld"><span>Page title <span class="cms-count" id="seoTitleN"></span></span><input id="seoTitle" maxlength="120"></label>
                <label class="fld"><span>Description <span class="cms-count" id="seoDescN"></span></span><textarea id="seoDesc" rows="4" maxlength="300"></textarea></label>
                <div class="cms-pick" id="seoImagePick"></div>
                <p class="muted tiny">Search engines show about 60 characters of the title and 155 of the description. The picture shows when the page is shared (1200 × 630 works best).</p>
              </section>
                <div class="cms-toolbar" role="search">
                  <input type="search" id="pageFind" placeholder="Find words on this page" aria-label="Find words on this page">
                  <label class="cms-inline"><input type="checkbox" id="pageOnlyChanged"> Only what I changed</label>
                  <span class="muted tiny" id="pageCount" role="status" aria-live="polite"></span>
                </div>
                <div id="pageFields"></div>
              </div>

              <div id="edSite" hidden>
                <section class="side-card">
                  <h3>Contact</h3>
                  <label class="fld"><span>Contact email (every footer)</span><input id="set_email" type="email" maxlength="190" autocomplete="off"></label>
                  <div class="cms-two">
                    <label class="fld"><span>Place</span><input id="set_place" maxlength="80"></label>
                    <label class="fld"><span>Country</span><input id="set_country" maxlength="60"></label>
                  </div>
                  <label class="fld"><span>Copyright line</span><input id="set_copyright" maxlength="120"></label>
                </section>
                <section class="side-card">
                  <h3>Social links</h3>
                  <div id="setSocials"></div>
                  <p class="muted tiny">Leave a link empty to hide its icon. Publishing writes the new footer into every page at once.</p>
                </section>
              </div>
            </div>
            <aside class="cms-col cms-revs" id="docRevs" hidden aria-label="History">
              <section class="side-card">
                <div class="cms-card-h"><h3>History</h3><button class="btn btn-outline btn-sm" id="revCmpDraft" type="button" hidden>Compare draft with live</button></div>
                <ol class="cms-timeline" id="revList"></ol>
              </section>
              <section class="side-card" id="revCompare" hidden aria-live="polite">
                <div class="cms-card-h"><h3 id="revCmpTitle">Compare</h3><button class="cms-x" type="button" id="revCmpClose" aria-label="Close the comparison">×</button></div>
                <div id="revCmpBody"></div>
              </section>
            </aside>
          </div>
        </section>
      </div>
    </div>
    <dialog class="cms-dialog cms-dialog--sm" id="wfDialog" aria-labelledby="wfDlgTitle">
      <form method="dialog" id="wfForm">
        <div class="cms-dialog-h"><h2 id="wfDlgTitle"></h2><button class="cms-x" value="cancel" aria-label="Close">×</button></div>
        <p class="muted" id="wfDlgText"></p>
        <label class="fld" id="wfAtWrap" hidden><span>Goes live on (Lagos time)</span><input type="datetime-local" id="wfAt"></label>
        <label class="fld" id="wfNoteWrap" hidden><span id="wfNoteLabel">Note</span><textarea id="wfNote" rows="3" maxlength="500"></textarea></label>
        <p class="cms-msg" id="wfDlgMsg" role="alert" hidden></p>
        <div class="cms-actions cms-dialog-f"><button class="btn btn-outline btn-sm" value="cancel">Go back</button><button class="btn btn-primary btn-sm" id="wfDlgGo" value="go">Confirm</button></div>
      </form>
    </dialog>
  </main>

  <!-- MEDIA LIBRARY (admin/site.js, lib/Media.php) -->
  <main class="studio-main" id="mediaView" hidden>
    <div class="studio-head">
      <div><h1>Media</h1><p class="muted">Every picture and video the site uses. Upload once, use anywhere. Edit pictures here — the original is always kept.</p></div>
      <div class="cms-actions">
        <label class="btn btn-primary btn-sm cms-file">Upload<input type="file" id="mediaFile" accept="image/jpeg,image/png,image/webp,image/gif,video/mp4,video/webm,.m4v,.mov" multiple></label>
      </div>
    </div>
    <div class="cms-toolbar" role="search">
      <input type="search" id="mediaQ" placeholder="Search by name or description" aria-label="Search media">
      <div class="cms-seg cms-seg--sm" role="radiogroup" aria-label="Show">
        <label><input type="radio" name="mediaKind" value="" checked> <span>All</span></label>
        <label><input type="radio" name="mediaKind" value="image"> <span>Pictures</span></label>
        <label><input type="radio" name="mediaKind" value="video"> <span>Videos</span></label>
      </div>
      <span class="muted" id="mediaCount" role="status" aria-live="polite"></span>
    </div>
    <div class="cms-drop" id="mediaDrop">Drop pictures or videos here to upload them</div>
    <ul class="cms-uploads" id="mediaUploads" aria-live="polite"></ul>
    <div class="cms-media">
      <ul class="cms-grid" id="mediaGrid" aria-label="Media"></ul>
      <aside class="cms-detail side-card" id="mediaDetail" hidden aria-label="Selected item"></aside>
    </div>
    <div class="cms-more"><button class="btn btn-outline btn-sm" id="mediaMore" type="button" hidden>Show more</button></div>
  </main>

  <!-- Choose from the media library (homepage fields) -->
  <dialog class="cms-dialog" id="mediaPicker" aria-labelledby="mediaPickerH">
    <div class="cms-dialog-h"><h2 id="mediaPickerH">Choose</h2><button class="cms-x" type="button" data-close aria-label="Close">×</button></div>
    <div class="cms-toolbar">
      <input type="search" id="pickQ" placeholder="Search" aria-label="Search the library">
      <label class="btn btn-outline btn-sm cms-file">Upload new<input type="file" id="pickFile"></label>
    </div>
    <ul class="cms-uploads" id="pickUploads" aria-live="polite"></ul>
    <ul class="cms-grid cms-grid--pick" id="pickGrid"></ul>
  </dialog>

  <!-- Edit a picture: crop, rotate, flip, size -->
  <dialog class="cms-dialog cms-dialog--wide" id="imgEditor" aria-labelledby="imgEditorH">
    <div class="cms-dialog-h"><h2 id="imgEditorH">Edit picture</h2><button class="cms-x" type="button" data-close aria-label="Close">×</button></div>
    <div class="cms-editor">
      <div class="cms-stage"><canvas id="edCanvas" tabindex="0" aria-label="The picture and its crop frame. Drag the frame or its corners; or use the arrow keys to move it and Shift with the arrow keys to resize it."></canvas></div>
      <div class="cms-edtools">
        <div class="cms-tool"><span class="muted">Shape</span>
          <div class="cms-seg cms-seg--sm" role="radiogroup" aria-label="Crop shape" id="edAspect"></div></div>
        <div class="cms-tool"><span class="muted">Turn and flip</span>
          <div class="cms-btnrow">
            <button class="btn btn-outline btn-sm" type="button" data-rot="-90">↺ Left</button>
            <button class="btn btn-outline btn-sm" type="button" data-rot="90">↻ Right</button>
            <button class="btn btn-outline btn-sm" type="button" data-flip="h" aria-pressed="false">⇋ Mirror</button>
            <button class="btn btn-outline btn-sm" type="button" data-flip="v" aria-pressed="false">⇵ Upside down</button>
          </div></div>
        <div class="cms-tool cms-tool--nums">
          <label>X<input type="number" id="edX" min="0"></label><label>Y<input type="number" id="edY" min="0"></label>
          <label>Width<input type="number" id="edW" min="16"></label><label>Height<input type="number" id="edH" min="16"></label>
        </div>
        <label class="fld"><span>Largest width (pixels)</span><select id="edMax"></select></label>
        <p class="muted tiny" id="edInfo"></p>
        <div class="cms-btnrow">
          <button class="btn btn-outline btn-sm" type="button" id="edReset">Start over</button>
          <button class="btn btn-primary btn-sm" type="button" id="edSave">Save picture</button>
        </div>
        <p class="cms-msg" id="edMsg" role="alert" hidden></p>
      </div>
    </div>
  </dialog>

  <!-- DESIGN STUDIO (superadmin · site brand / accent) -->
  <main class="studio-main" id="designView" hidden>
    <div class="studio-head">
      <div><h1>Design</h1><p class="muted">Set the site’s brand accent. It applies across the member portal, Diary, Academy, Community and this Studio — instantly, and reversible anytime.</p></div>
      <button class="btn btn-outline btn-sm" id="brandReset">Reset to default</button>
    </div>
    <div class="db-grid">
      <div class="side-card">
        <h3>Brand colours</h3>
        <label class="fld"><span>Accent</span><input id="br_accent" type="color" value="#f3b416" /></label>
        <label class="fld"><span>Accent — deep (hover &amp; links)</span><input id="br_deep" type="color" value="#b07e08" /></label>
        <div class="editor-actions" style="margin-top:10px">
          <button class="btn btn-primary" id="brandSave">Save &amp; apply</button>
        </div>
        <p class="db-msg" id="brandMsg" role="status" aria-live="polite"></p>
        <p class="muted tiny">Keep the deep shade a little darker than the accent for readable hovers and links. Default: gold #f3b416 / #b07e08.</p>
      </div>
      <div class="side-card">
        <h3>Live preview</h3>
        <div class="brand-pv" id="brandPreview"></div>
      </div>
    </div>
  </main>

  <!-- SIGN-IN (security policy + illustrations) -->
  <main class="studio-main" id="signinView" hidden>
    <div class="studio-head">
      <div><h1>Sign-in</h1><p class="muted">Control how members sign in — the security policy and the art beside the <a href="/login" target="_blank" rel="noopener">sign-in form</a>.</p></div>
    </div>

    <div class="side-card" style="max-width:680px;margin-bottom:28px">
      <h3>Security policy</h3>
      <p class="muted" style="margin-top:-4px">Which methods members may use, and the layers around them. Changes apply immediately. At least one method always stays on.</p>
      <form id="authPolicyForm" class="ap-form">
        <fieldset class="ap-group">
          <legend>Allowed sign-in methods</legend>
          <label class="fld checkbox"><input type="checkbox" data-ap="allow_otp" /> <span>Email one-time code <b>(passwordless)</b> — the recommended primary method</span></label>
          <label class="fld checkbox"><input type="checkbox" data-ap="allow_password" /> <span>Email &amp; password</span></label>
          <label class="fld checkbox"><input type="checkbox" data-ap="allow_google" /> <span>Continue with Google <em id="apGoogleNote" class="muted"></em></span></label>
        </fieldset>
        <fieldset class="ap-group">
          <legend>One-time code</legend>
          <label class="fld"><span>Code length (4–8 digits)</span><input type="number" min="4" max="8" data-ap="otp_length" /></label>
          <label class="fld"><span>Valid for (seconds, 60–1800)</span><input type="number" min="60" max="1800" step="30" data-ap="otp_ttl" /></label>
          <label class="fld"><span>Max wrong tries per code (3–10)</span><input type="number" min="3" max="10" data-ap="otp_max_attempts" /></label>
        </fieldset>
        <fieldset class="ap-group">
          <legend>Passwords</legend>
          <label class="fld"><span>Minimum length (6–64)</span><input type="number" min="6" max="64" data-ap="password_min_len" /></label>
          <label class="fld checkbox"><input type="checkbox" data-ap="password_require_mixed" /> <span>Require both letters and numbers</span></label>
          <label class="fld checkbox"><input type="checkbox" data-ap="require_otp_for_org" /> <span>Force <b>@afrovanguard.org.ng</b> accounts to use a code (no password)</span></label>
        </fieldset>
        <fieldset class="ap-group">
          <legend>Sessions &amp; brute-force lockout</legend>
          <label class="fld"><span>Stay signed in (days, 1–90)</span><input type="number" min="1" max="90" data-ap="session_ttl_days" /></label>
          <label class="fld"><span>Lock after N failed sign-ins (0 = off)</span><input type="number" min="0" max="100" data-ap="lockout_threshold" /></label>
          <label class="fld"><span>Lock duration (minutes)</span><input type="number" min="1" max="1440" data-ap="lockout_minutes" /></label>
        </fieldset>
        <button type="button" class="btn btn-primary btn-sm" id="apSave">Save security settings</button>
      </form>
    </div>

    <div class="side-card" style="max-width:680px;margin-bottom:28px">
      <h3>Add an illustration</h3>
      <div class="art-add-grid">
        <div>
          <div class="cover-preview" id="artPreview"><span>No image yet</span></div>
          <input type="file" id="artFile" accept="image/*" hidden />
          <div class="cover-actions"><button type="button" class="btn btn-outline btn-sm" id="artUploadBtn">Upload image</button></div>
          <input id="art_image" type="hidden" />
        </div>
        <div>
          <label class="fld"><span>Label (for your reference)</span><input id="art_label" placeholder="e.g. Christmas — children" /></label>
          <label class="fld"><span>Schedule</span>
            <select id="art_kind">
              <option value="always">Always (year-round rotation)</option>
              <option value="annual">Holiday — every year (MM-DD window)</option>
              <option value="range">Date range — one-off</option>
            </select>
          </label>
          <div id="artAnnual" hidden>
            <div class="art-dates">
              <label class="fld"><span>From (MM-DD)</span><input id="art_start_md" placeholder="12-24" pattern="\d{2}-\d{2}" /></label>
              <label class="fld"><span>To (MM-DD)</span><input id="art_end_md" placeholder="01-02" pattern="\d{2}-\d{2}" /></label>
            </div>
            <p class="muted tiny">Repeats every year. A wrap like 12-24 → 01-02 covers the festive season.</p>
          </div>
          <div id="artRange" hidden>
            <div class="art-dates">
              <label class="fld"><span>From</span><input id="art_start_date" type="date" /></label>
              <label class="fld"><span>To</span><input id="art_end_date" type="date" /></label>
            </div>
          </div>
          <label class="fld checkbox"><input type="checkbox" id="art_active" checked /> <span>Active</span></label>
          <button type="button" class="btn btn-primary btn-sm" id="artSaveBtn">Add illustration</button>
        </div>
      </div>
    </div>

    <div class="entry-list" id="artList"></div>
  </main>

  <?= StaffUi::foot() ?>
  <!-- TinyMCE (self-hosted, /assets/vendor/tinymce/) is NOT loaded here: it is
       485 KB parsed before anything else on the page could run, on every visit,
       including the sign-in screen. admin/app.js loads it the first time an
       editor opens (initTiny); until then, and if it is missing, the field is a
       plain textarea. -->
  <!-- The one search (Ctrl+K): every Studio screen, the member desk's panes, and the other staff consoles. -->
  <div class="find-backdrop" id="findBox" hidden>
    <div class="find-box" role="dialog" aria-modal="true" aria-labelledby="findTitle">
      <h2 id="findTitle" class="sr-only">Find a screen</h2>
      <div role="search">
        <label class="sr-only" for="findInput">Find a screen or console</label>
        <input id="findInput" type="search" autocomplete="off" spellcheck="false" placeholder="Find a screen… try bank, dues, appeals, roles" role="combobox" aria-expanded="true" aria-controls="findList" aria-autocomplete="list" />
      </div>
      <p class="sr-only" id="findCount" role="status" aria-live="polite"></p>
      <ul class="find-list" id="findList" role="listbox" aria-label="Matches"></ul>
      <p class="find-keys"><kbd>↑</kbd> <kbd>↓</kbd> to move · <kbd>Enter</kbd> to open · <kbd>Esc</kbd> to close</p>
    </div>
  </div>
  <script type="application/json" id="studioSections"><?= json_encode(StudioSections::forPage(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
  <script src="/admin/app.js?v=<?= (int) @filemtime(__DIR__ . '/app.js') ?>" defer></script>
  <script src="/assets/site/avc-photo.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/site/avc-photo.js') ?>" defer></script>
  <script src="/admin/card-photo.js?v=<?= (int) @filemtime(__DIR__ . '/card-photo.js') ?>" defer></script>
  <script src="/admin/site.js?v=<?= (int) @filemtime(__DIR__ . '/site.js') ?>" defer></script>
  <script src="/admin/learners.js?v=<?= (int) @filemtime(__DIR__ . '/learners.js') ?>" defer></script>
  <script src="/admin/panels.js?v=<?= (int) @filemtime(__DIR__ . '/panels.js') ?>" defer></script>
  <script src="/assets/site/bio-count.js?v=<?= (int) @filemtime(dirname(__DIR__) . '/assets/site/bio-count.js') ?>" defer></script>
</body>
</html>
