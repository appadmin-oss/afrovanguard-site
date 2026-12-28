// Renders tools/video/healer-of-africa.html to an MP4 with the song (ADR 0148).
//   node tools/video/render.js [out.mp4] [--from=s --to=s for a short test]
// Needs Playwright's Chromium and ffmpeg. Each frame is drawn at its exact time,
// so the video is the same every run: frame n is t = n/30 s.
const { chromium } = require('playwright');
const { spawn } = require('child_process');
const path = require('path');
const here = __dirname, root = path.join(here, '..', '..');
const arg = k => (process.argv.find(a => a.startsWith(`--${k}=`)) || '').split('=')[1];
const out = process.argv[2] && !process.argv[2].startsWith('--') ? process.argv[2] : path.join(root, 'assets/video/the-healer-of-africa.mp4');
const FPS = 30, from = +(arg('from') || 0), to = +(arg('to') || 329.4);
(async () => {
  const b = await chromium.launch({ args: ['--allow-file-access-from-files'] });
  const p = await b.newPage({ viewport: { width: 1920, height: 1080 } });
  await p.goto('file://' + path.join(here, 'healer-of-africa.html'));
  await p.evaluate(() => window.ready);
  const ff = spawn('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-y',
    '-f', 'image2pipe', '-c:v', 'mjpeg', '-framerate', String(FPS), '-i', '-',
    '-ss', String(from), '-t', String(to - from), '-i', path.join(root, 'assets/audio/the-healer-of-africa.mp3'),
    '-map', '0:v', '-map', '1:a', '-c:v', 'libx264', '-preset', 'slow', '-crf', '20', '-tune', 'animation',
    '-pix_fmt', 'yuv420p', '-r', String(FPS), '-c:a', 'aac', '-b:a', '160k', '-movflags', '+faststart', '-shortest', out],
    { stdio: ['pipe', 'inherit', 'inherit'] });
  const n0 = Math.round(from * FPS), n1 = Math.round(to * FPS);
  for (let n = n0; n < n1; n++) {
    const url = await p.evaluate(t => window.frameJpeg(t, .93), n / FPS);
    const ok = ff.stdin.write(Buffer.from(url.slice(url.indexOf(',') + 1), 'base64'));
    if (!ok) await new Promise(r => ff.stdin.once('drain', r));
    if (n % 600 === 0) console.log(`frame ${n}/${n1}`);
  }
  ff.stdin.end(); await new Promise(r => ff.on('close', r)); await b.close();
  console.log('wrote', out);
})();
