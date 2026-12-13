// Supplementary probes: correct URLs + real interactions missed in pass 1.
const { chromium } = require('playwright');
const fs = require('fs');
const BASE = 'http://127.0.0.1:80';
const OUT = '/tmp/e2e';
const results = JSON.parse(fs.readFileSync(OUT+'/results.json'));
function log(area,name,status,detail,shot){ results.push({area,name,status,detail:(detail||'').toString().slice(0,300),shot,ts:new Date().toISOString()}); fs.writeFileSync(OUT+'/results.json', JSON.stringify(results,null,1)); }
async function shot(page,name){ const f=`${OUT}/shots/${name}.png`; try{ await page.screenshot({path:f,fullPage:true,timeout:15000}); return name+'.png'; }catch{ try{ await page.screenshot({path:f,timeout:8000}); return name+'.png'; }catch{ return null; } } }
(async()=>{
  const browser = await chromium.launch();
  const ctx = await browser.newContext({viewport:{width:1440,height:900}});
  const page = await ctx.newPage();
  page.setDefaultTimeout(12000);
  await page.goto(BASE+'/login',{waitUntil:'domcontentloaded'});
  await page.fill('input[name="username"]','sysop');
  await page.fill('input[name="password"]','TestPass2026');
  await Promise.all([page.waitForNavigation({timeout:15000}).catch(()=>null), page.click('button[type="submit"],input[type="submit"]')]);
  // freeleech display on torrents list
  try{
    await page.goto(BASE+'/torrents.php',{waitUntil:'domcontentloaded'});
    await page.waitForTimeout(800);
    const html = await page.content();
    const hasFree = /free|спец|sztaki|ico_free/i.test(html);
    const s = await shot(page,'verify-freeleech-list');
    log('verify','freeleech-display', hasFree?'PASS':'WARN', 'freeleech markers in list html='+hasFree, s);
  }catch(e){ log('verify','freeleech-display','ERROR',e.message,null); }
  // bonus-log correct URL
  try{
    const r = await page.goto(BASE+'/web/bonus-log',{waitUntil:'domcontentloaded',timeout:15000});
    const s = await shot(page,'bonus-history-correct');
    log('bonus','history-correct-url', r.status()===200?'PASS':'FAIL','status='+r.status(), s);
  }catch(e){ log('bonus','history-correct-url','ERROR',e.message,null); }
  // details page: peers + files tabs via web route
  try{
    await page.goto(BASE+'/torrents.php',{waitUntil:'domcontentloaded'});
    const html = await page.content();
    const m = html.match(/details\.php\?id=(\d+)/) || html.match(/\/details\/(\d+)/);
    const tid = m ? m[1] : '3';
    await page.goto(BASE+'/details.php?id='+tid,{waitUntil:'domcontentloaded'});
    await page.waitForTimeout(700);
    const dh = await page.content();
    const s1 = await shot(page,'verify-details-full');
    const hasPeers = /peer|сид|leecher|seeder/i.test(dh);
    const hasFiles = /filelist|файл|numfiles|\.mkv|\.mp4/i.test(dh);
    const hasTech = /MediaInfo|General|Matroska|technical/i.test(dh);
    log('verify','details-peers-files-mediainfo', (hasPeers&&hasFiles)?'PASS':'WARN', `peers=${hasPeers} files=${hasFiles} mediainfo=${hasTech}`, s1);
    // scroll through page for rendering of all sections then screenshot sections
  }catch(e){ log('verify','details-deep','ERROR',e.message,null); }
  // shoutbox real post — inspect actual input names
  try{
    await page.goto(BASE+'/shoutbox.php',{waitUntil:'domcontentloaded'});
    const inputs = await page.$$eval('input,textarea', els => els.map(e=>e.name+':'+e.tagName).slice(0,10).join(','));
    const sbInput = page.locator('input[name="shbox_text"],textarea[name="shbox_text"],input[name="message"],textarea[name="message"],textarea').first();
    if (await sbInput.count()) {
      await sbInput.fill('E2E shout test '+Date.now());
      const btn = page.locator('input[type="submit"],button[type="submit"]').first();
      await btn.click().catch(()=>{});
      await page.waitForTimeout(1500);
    }
    const s = await shot(page,'shoutbox-after-post');
    log('shoutbox','post-real', 'DONE','inputs: '+inputs, s);
  }catch(e){ log('shoutbox','post-real','ERROR',e.message,null); }
  // messages real send — inspect form
  try{
    await page.goto(BASE+'/web/sendmessage?receiver=10001',{waitUntil:'domcontentloaded'});
    const forms = await page.$$eval('input,textarea,select', els => els.map(e=>(e.name||e.id)+':'+e.tagName).slice(0,12).join(','));
    const body = page.locator('textarea').first();
    if (await body.count()) {
      await body.fill('E2E prerelease PM body');
      const subj = page.locator('input[name="subject"]');
      if (await subj.count()) await subj.fill('E2E subject');
      await page.locator('input[type="submit"],button[type="submit"]').first().click().catch(()=>{});
      await page.waitForTimeout(1500);
    }
    const s = await shot(page,'messages-after-send');
    log('messages','send-real','DONE','fields: '+forms, s);
  }catch(e){ log('messages','send-real','ERROR',e.message,null); }
  // registration flow — public signup in fresh context
  try{
    const ctx2 = await browser.newContext();
    const p2 = await ctx2.newPage();
    await p2.goto(BASE+'/signup.php',{waitUntil:'domcontentloaded'});
    const html = await p2.content();
    const open = !/invitation only|закрыт|closed/i.test(html) || /username/i.test(html);
    const s = await shot(p2,'verify-signup-form');
    log('auth','signup-form-render', /username|email/i.test(html)?'PASS':'WARN','form fields present',s);
    await ctx2.close();
  }catch(e){ log('auth','signup-form-render','ERROR',e.message,null); }
  // attachments: upload page has image attachment controls?
  try{
    await page.goto(BASE+'/upload.php',{waitUntil:'domcontentloaded'});
    const html = await page.content();
    const hasImg = /image|screenshot|attach|cover/i.test(html);
    const s = await shot(page,'verify-upload-attachments');
    log('verify','upload-attachment-controls', hasImg?'PASS':'WARN','image/cover controls in form='+hasImg, s);
  }catch(e){ log('verify','upload-attachments','ERROR',e.message,null); }
  await browser.close();
  console.log('SUPPLEMENT_DONE');
})();
