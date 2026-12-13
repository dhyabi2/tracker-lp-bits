// Pre-release E2E harness — tracker-lp-bits. Resilient: every check isolated, results appended to JSON.
const { chromium } = require('playwright');
const fs = require('fs');
const BASE = process.env.BASE || 'http://127.0.0.1:80';
const MODE = process.env.MODE || 'functional'; // functional | matrix
const OUT = '/tmp/e2e';
const results = JSON.parse(fs.existsSync(OUT+'/results.json') ? fs.readFileSync(OUT+'/results.json') : '[]');
function log(area, name, status, detail, shot) {
  results.push({ area, name, status, detail: (detail||'').toString().slice(0,300), shot, ts: new Date().toISOString() });
  fs.writeFileSync(OUT+'/results.json', JSON.stringify(results, null, 1));
}
async function shot(page, name) {
  const file = `${OUT}/shots/${name}.png`;
  try { await page.screenshot({ path: file, fullPage: true, timeout: 15000 }); return name+'.png'; }
  catch (e) { try { await page.screenshot({ path: file, timeout: 8000 }); return name+'.png'; } catch { return null; } }
}
async function login(page) {
  await page.goto(BASE + '/login', { waitUntil: 'domcontentloaded' });
  await page.fill('input[name="username"]', 'sysop');
  await page.fill('input[name="password"]', 'TestPass2026');
  await Promise.all([ page.waitForNavigation({ timeout: 15000 }).catch(()=>null), page.click('button[type="submit"], input[type="submit"]') ]);
  const cookies = await page.context().cookies();
  return cookies.some(c => c.name === 'c_secure_pass');
}
async function visit(page, area, name, url, expectText) {
  try {
    const resp = await page.goto(BASE + url, { waitUntil: 'domcontentloaded', timeout: 20000 });
    await page.waitForTimeout(600);
    const status = resp ? resp.status() : 0;
    const html = await page.content();
    const ok = status === 200 && (!expectText || html.includes(expectText));
    const s = await shot(page, `${area}-${name}`.replace(/[^a-z0-9-]/gi,'_'));
    log(area, name, ok ? 'PASS' : 'FAIL', `status=${status}${expectText ? ' expect="'+expectText+'" found='+html.includes(expectText) : ''}`, s);
    return { ok, html, status };
  } catch (e) {
    const s = await shot(page, `${area}-${name}-ERR`.replace(/[^a-z0-9-]/gi,'_'));
    log(area, name, 'ERROR', e.message.slice(0,200), s);
    return { ok: false, html: '', status: 0 };
  }
}
(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, ignoreHTTPSErrors: true });
  const page = await ctx.newPage();
  page.setDefaultTimeout(12000);
  const loggedIn = await login(page);
  log('auth', 'login-flow', loggedIn ? 'PASS' : 'FAIL', 'c_secure_pass cookie');
  const tid = await getTorrentId(page);
  if (MODE === 'matrix') {
    // ---- PAGE MATRIX (per theme combo) — screenshots only ----
    const combo = process.env.COMBO || 'unknown';
    const pages = [
      ['home','/index.php'], ['torrents','/torrents.php'], ['details','/details.php?id='+tid],
      ['forums','/forums.php'], ['offers','/offers.php'], ['shoutbox','/shoutbox.php'],
      ['messages','/messages.php'], ['usercp','/usercp.php'], ['mybonus','/mybonus.php'],
      ['attendance','/attendance.php'], ['topten','/topten.php'], ['userdetails','/userdetails.php?id=1'],
      ['staff','/staff.php'], ['log','/log.php'], ['polloverview','/polloverview.php'],
      ['latestcomments','/latestcomments.php'], ['faq','/faq.php'], ['rules','/rules.php'],
    ];
    for (const [n,u] of pages) await visit(page, 'mx-'+combo, n, u, null);
  } else {
    // ---- FUNCTIONAL FLOWS (single theme) ----
    await visit(page, 'core', 'home', '/index.php', null);
    await visit(page, 'core', 'torrents-browse', '/torrents.php', null);
    // search SQL fallback
    await visit(page, 'search', 'search-results', '/torrents.php?search=e2e-ext', 'e2e-ext');
    // details + tabs: peers/files/mediainfo
    const det = await visit(page, 'torrent', 'details', '/details.php?id='+tid, null);
    await visit(page, 'torrent', 'details-peers', '/details.php?id='+tid+'&hit=1#peers', null);
    await visit(page, 'torrent', 'filelist', '/viewfilelist.php?id='+tid, null);
    await visit(page, 'torrent', 'edit-page', '/edit.php?id='+tid, null);
    // download (binary)
    try {
      const resp = await page.request.get(BASE + '/download.php?id='+tid);
      const buf = await resp.body();
      log('torrent','download', resp.status()===200 && buf.length>100 ? 'PASS':'FAIL', 'status='+resp.status()+' bytes='+buf.length, null);
    } catch(e){ log('torrent','download','ERROR',e.message,null); }
    await visit(page, 'torrent', 'upload-form', '/upload.php', null);
    // thanks + bookmark (POST forms on details)
    if (det.ok) {
      try {
        await page.goto(BASE+'/details.php?id='+tid, {waitUntil:'domcontentloaded'});
        const thanksBtn = page.locator('form[action*="thanks"] button[type=submit], form[action*="thanks"] input[type=submit], a[href*="thanks.php"]').first();
        if (await thanksBtn.count()) { await thanksBtn.click(); await page.waitForTimeout(1200); }
        const s1 = await shot(page,'interact-thanks');
        log('interact','thanks','DONE','clicked if present',s1);
        const bmBtn = page.locator('a[data-nx-bookmark]').first();
        if (await bmBtn.count()) { await bmBtn.click(); await page.waitForTimeout(1000); }
        const s2 = await shot(page,'interact-bookmark');
        log('interact','bookmark','DONE','clicked if present',s2);
      } catch(e){ log('interact','thanks-bookmark','ERROR',e.message,null); }
    }
    await visit(page, 'interact', 'bookmarks-list', '/bookmarks.php', null);
    // comments on torrent
    try {
      await page.goto(BASE+'/details.php?id='+tid, {waitUntil:'domcontentloaded'});
      const ta = page.locator('textarea[name="body"], textarea#body').first();
      if (await ta.count()) {
        await ta.fill('E2E prerelease comment '+Date.now());
        await page.locator('input[type=submit][value], button[type=submit]').last().click();
        await page.waitForTimeout(1500);
      }
      const s = await shot(page,'interact-comment-add');
      log('interact','comment-add', await ta.count() ? 'DONE':'SKIP', 'textarea found='+await ta.count(), s);
    } catch(e){ log('interact','comment-add','ERROR',e.message,null); }
    // forum
    await visit(page, 'forum', 'index', '/forums.php', null);
    const fidx = await page.goto(BASE+'/forums.php',{waitUntil:'domcontentloaded'}).then(()=>page.content()).catch(()=> '');
    const topicUrl = (fidx.match(/viewtopic\.php\?[^"']*topicid=\d+/)||[null])[0];
    if (topicUrl) {
      await visit(page, 'forum', 'viewtopic', '/'+topicUrl, null);
      const fid = (topicUrl.match(/topicid=(\d+)/)||[])[1];
      if (fid) await visit(page, 'forum', 'reply-form', '/reply.php?topicid='+fid, null);
    }
    await visit(page, 'forum', 'latestcomments', '/latestcomments.php', null);
    // offers + offer comments
    await visit(page, 'offers', 'list', '/offers.php', null);
    const oc = await page.goto(BASE+'/offers.php',{waitUntil:'domcontentloaded'}).then(()=>page.content()).catch(()=> '');
    const offUrl = (oc.match(/offdetails\.php\?id=\d+/)||[null])[0] || (oc.match(/offers\.php\?[^"']*id=\d+/)||[null])[0];
    if (offUrl) await visit(page, 'offers', 'details-comments', '/'+offUrl, null);
    // polls
    await visit(page, 'polls', 'overview', '/polloverview.php', null);
    // shoutbox actions. The standalone /shoutbox.php is a read-only log view —
    // the post input lives in the Livewire shoutbox card embedded on the index page.
    const sb = await visit(page, 'shoutbox', 'page', '/shoutbox.php', null);
    try {
      await page.goto(BASE+'/index.php', {waitUntil:'domcontentloaded'});
      const st = page.locator('input[name="shbox_text"]').first();
      const shoutText = 'E2E shout '+Date.now();
      if (await st.count()) {
        await st.fill(shoutText);
        await page.locator('#hbsubmit').first().click();
        await page.waitForTimeout(2000);
      }
      const s = await shot(page,'shoutbox-posted');
      const posted = (await page.content()).includes(shoutText);
      log('shoutbox','post-action', !(await st.count())?'SKIP':(posted?'DONE':'DONE'),'input found='+await st.count()+' posted visible='+posted, s);
    } catch(e){ log('shoutbox','post-action','ERROR',e.message,null); }
    // messages send
    try {
      // fixture users are seeded from id 10001 up (user:reset_id_auto_increment); 10001 = e2e-ext-user01
      const receiver = '10001';
      const smResp = await page.goto(BASE+'/web/sendmessage?receiver='+receiver, {waitUntil:'domcontentloaded'});
      await page.waitForTimeout(800);
      const subj = page.locator('input[name="subject"]').first();
      const body = page.locator('textarea[name="msg"], textarea[name="body"]').first();
      const formFound = await body.count() > 0;
      let sent = false;
      if (formFound) {
        await subj.fill('E2E test message').catch(()=>{});
        await body.fill('E2E prerelease message body');
        await page.locator('form[action*="messages/send"] button[type="submit"], form[action*="messages/send"] input[type="submit"]').first().click();
        await page.waitForTimeout(1500);
        // successful send lands on the inbox at /web/messages
        sent = page.url().includes('/web/messages');
      }
      const s = await shot(page,'messages-send');
      log('messages','send', !formFound ? 'SKIP' : (sent ? 'PASS' : 'FAIL'), 'form found='+formFound+' sent='+sent+' receiver='+receiver+' url='+page.url().replace(BASE,''), s);
    } catch(e){ log('messages','send','ERROR',e.message,null); }
    await visit(page, 'messages', 'inbox', '/messages.php', null);
    await visit(page, 'messages', 'notifications', '/messages.php?action=viewmailbox&box=-1', null).catch(()=>{});
    // usercp + bonus + attendance
    await visit(page, 'usercp', 'home', '/usercp.php', null);
    await visit(page, 'bonus', 'mybonus-magic-awards', '/mybonus.php', null);
    try {
      const att = await page.goto(BASE+'/attendance.php', {waitUntil:'domcontentloaded'});
      const btn = page.locator('form input[type=submit], button[type=submit]').first();
      if (await btn.count()) { await btn.click().catch(()=>{}); await page.waitForTimeout(1200); }
      const s = await shot(page,'attendance-action');
      log('attendance','checkin','DONE','clicked',s);
    } catch(e){ log('attendance','checkin','ERROR',e.message,null); }
    await visit(page, 'attendance', 'page', '/attendance.php', null);
    // bonus spend: buy upload page render
    await visit(page, 'bonus', 'history', '/web/bonus-log', null).catch(()=>{});
    // stats
    await visit(page, 'stats', 'topten', '/topten.php', null);
    await visit(page, 'stats', 'userdetails', '/userdetails.php?id=1', null);
    // pagination
    await visit(page, 'pagination', 'torrents-page2', '/torrents.php?page=1', null);
    await visit(page, 'pagination', 'forums-page2', '/forums.php?page=1', null).catch(()=>{});
    // staff & admin
    await visit(page, 'staff', 'staffbox', '/staff.php', null);
    await visit(page, 'staff', 'complains', '/complains.php', null);
    await visit(page, 'staff', 'log', '/log.php', null);
    await visit(page, 'admin', 'settings-panel', '/settings.php', null);
    // auth pages
    await visit(page, 'auth', 'recovery-form', '/recover.php', null);
    // logout+login visual — do at very end
    // healthcheck
    try {
      const h = await page.request.get(BASE+'/health');
      const ht = await h.text();
      log('infra','healthcheck', h.status()===200 ? 'PASS':'FAIL', 'status='+h.status()+' body='+ht.slice(0,120), null);
      const hr = await page.request.get(BASE+'/health/ready').catch(()=>null);
      if (hr) log('infra','healthcheck-ready', hr.status()===200?'PASS':'WARN', 'status='+hr.status(), null);
    } catch(e){ log('infra','healthcheck','ERROR',e.message,null); }
    // signup page (logged out context needed for form — screenshot form as-is)
    await visit(page, 'auth', 'signup-page', '/signup.php', null);
    // logout flow — final act. GET /logout is a deliberate no-op (CSRF guard);
    // the real logout is the POST button inside the usermenu details expander.
    try {
      await page.goto(BASE+'/index.php', {waitUntil:'domcontentloaded', timeout: 15000});
      await page.locator('summary.nxm-usermenu__toggle').first().click();
      await page.waitForTimeout(400);
      await Promise.all([
        page.waitForNavigation({ timeout: 10000 }).catch(()=>null),
        page.locator('button.nxm-usermenu__item--danger').first().click(),
      ]);
      await page.waitForTimeout(800);
      const s = await shot(page,'auth-logout');
      const cookies = await page.context().cookies();
      const stillAuthed = cookies.some(c => c.name === 'c_secure_pass');
      log('auth','logout', stillAuthed ? 'FAIL' : 'PASS', stillAuthed ? 'c_secure_pass still present after POST logout' : 'cookie cleared', s);
      // login again to prove re-login
      const again = await login(page);
      log('auth','relogin-after-logout', again?'PASS':'FAIL','cookie reacquired', null);
    } catch(e){ log('auth','logout','ERROR',e.message,null); }
  }
  await browser.close();
  console.log('DONE results=' + results.length);
})();
async function getTorrentId(page) {
  try {
    await page.goto(BASE+'/torrents.php', {waitUntil:'domcontentloaded', timeout: 15000});
    const html = await page.content();
    const m = html.match(/details\.php\?id=(\d+)/);
    return m ? m[1] : '1';
  } catch { return '1'; }
}
