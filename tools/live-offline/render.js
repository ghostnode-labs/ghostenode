// SPDX-License-Identifier: AGPL-3.0-only
// GhostLive-Offline-Clip neu rechnen (eigene Zeichnung in clip.html, Wolf: assets/img/brand/wolf-512.png). Braucht Playwright und ffmpeg.
// Aufruf im Projektordner: node tools/live-offline/render.js  →  server/live-theme/ghostlive-offline.ts (für Owncast),
// assets/media/ghostlive-offline.mp4 und .jpg (für live.php).
const { chromium } = require('playwright'), fs = require('fs'), path = require('path'), { spawn, execFileSync } = require('child_process');
const root = path.resolve(__dirname, '../..');
const ts = path.join(root, 'server/live-theme/ghostlive-offline.ts'), media = path.join(root, 'assets/media/ghostlive-offline');
(async () => {
    const b = await chromium.launch(), p = await b.newPage({ viewport: { width: 1280, height: 720 } });
    const wolf = '"data:image/png;base64,' + fs.readFileSync(path.join(root, 'assets/img/brand/wolf-512.png')).toString('base64') + '"';
    await p.setContent(fs.readFileSync(path.join(__dirname, 'clip.html'), 'utf8').replace('WOLF', () => wolf));
    await p.evaluate(() => window.ready);
    const f = spawn('ffmpeg', ['-y', '-v', 'error', '-f', 'image2pipe', '-framerate', '24', '-c:v', 'mjpeg', '-i', '-', '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo',
        '-t', '8', '-c:v', 'libx264', '-profile:v', 'high', '-preset', 'slow', '-crf', '20', '-pix_fmt', 'yuv420p', '-g', '48', '-c:a', 'aac', '-b:a', '96k', '-f', 'mpegts', ts],
        { stdio: ['pipe', 'inherit', 'inherit'] });
    for (let i = 0; i < 192; i++) {
        const d = await p.evaluate(t => { draw(t); return document.getElementById('c').toDataURL('image/jpeg', 0.97); }, i / 24);
        if (!f.stdin.write(Buffer.from(d.split(',')[1], 'base64'))) await new Promise(r => f.stdin.once('drain', r));
    }
    f.stdin.end();
    await new Promise(r => f.on('close', r));
    await b.close();
    execFileSync('ffmpeg', ['-y', '-v', 'error', '-i', ts, '-map', '0:v', '-c', 'copy', '-movflags', '+faststart', media + '.mp4']);
    execFileSync('ffmpeg', ['-y', '-v', 'error', '-i', ts, '-vf', 'select=eq(n\\,185)', '-frames:v', '1', '-q:v', '4', '-update', '1', media + '.jpg']);
})();
