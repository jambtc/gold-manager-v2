// Real local routes/login, controlled server-contract events; no match or database mutations.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname));
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD);
const source = fs.readFileSync(path.resolve(__dirname, '../../web/bundles/fixture/pitch-3d.js'), 'utf8');
const body = source.replace('    w.GMPitch3D = {',
    `    w.__subState = function () { return { players:playerMeshes,waiting:subWaiting,current:subActive,queue:subQueue,
        ball:ballMesh,edge:FIELD_X,renderer:renderer,scene:scene,camera:camera }; };\n    w.GMPitch3D = {`);
async function login(page) {
    await page.goto(new URL('/site/login', base).href);
    await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
    await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
    await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
}
async function stage(page) {
    return page.evaluate(() => {
        GMCombiPitch.reset(); GMPitch3D.setPlaybackPaused(false);
        const s = __subState(), outgoing = [s.players.find(p => p.side === 'home' && p.gk), s.players.find(p => p.side === 'away' && p.line === 'midfield')];
        window.__subPairs = outgoing.map((p, index) => ({ type:'substitution', sequence_version:1, batch_id:277,
            pair_index:index, team_side:p.side, out:p.pid, in:90000000+index,
            sub_in:{player_id:90000000+index,name:`Reserve Player ${index}`,number:30+index,position:p.gk?'GK':'MF'} }));
        GMPitch3D.onEvent({type:'substitution_batch_start',sequence_version:1,pairs:__subPairs});
        return {ids:outgoing.map(p => p.pid),count:s.players.length};
    });
}
async function pair(page, index) {
    await page.evaluate(index => {
        const p = __subPairs[index]; GMPitch3D.onEvent(p);
        GMCombiPitch.applySubstitution(p.team_side,p.out,p.sub_in);
    }, index);
}
(async () => {
    const browser = await chromium.launch({executablePath:process.env.GM_CHROMIUM_PATH || undefined,args:['--enable-unsafe-swiftshader']});
    try {
        for (const width of [1440,390]) {
            const context = await browser.newContext({viewport:{width,height:1000},serviceWorkers:'block'});
            try {
                const page = await context.newPage(), errors = [];
                page.on('pageerror',e => errors.push(e.message));
                await page.route('**/pitch-3d.js*',r => r.fulfill({contentType:'application/javascript',body}));
                await page.route('**/stream/**',r => r.abort());
                await page.route('**/fixture/get-events?*',r => r.abort());
                await login(page);
                for (const name of ['live','replay']) {
                    const id = process.env[`GM_E2E_${name.toUpperCase()}_FIXTURE_ID`]; assert.match(id || '',/^[1-9][0-9]*$/);
                    const response = await page.goto(new URL(`/fixture/${name}?id=${id}`,base).href); assert.ok(response.ok());
                    await page.waitForFunction(() => window.__subState && __subState().players.length > 0);
                    await page.evaluate(() => { if(window.pauseReplay) pauseReplay(); document.getElementById('p3d-reset').click(); });
                    const outgoing = await stage(page);
                    await page.waitForFunction(() => Object.values(__subState().waiting).every(p => p.mesh.children[0].material.map.image));
                    const waiting = await page.evaluate(() => {
                        const s=__subState(); return Object.values(s.waiting).map(p => {
                            const projected=p.mesh.position.clone().add(new THREE.Vector3(0,2,0)).project(s.camera);
                            return {outside:p.mesh.position.x>s.edge,x:projected.x,y:projected.y};
                        });
                    });
                    assert.equal(waiting.length,2); waiting.forEach(p => {assert.ok(p.outside);assert.ok(Math.abs(p.x)<.98 && Math.abs(p.y)<.98,JSON.stringify(p));});
                    await pair(page,0);
                    await page.waitForFunction(() => __subState().current && Date.now()-__subState().current.started>700);
                    await page.evaluate(() => GMPitch3D.setPlaybackPaused(true));
                    const before = await page.evaluate(() => { const s=__subState();return {incomingX:s.current.waiting.mesh.position.x,waitX:s.current.waiting.waiting.x,outX:s.current.out.mesh.position.x,fromX:s.current.from.x}; });
                    assert.equal(before.incomingX,before.waitX); assert.notEqual(before.outX,before.fromX);
                    await page.locator('#pitch-3d-canvas canvas').screenshot({path:`/tmp/gm-subs-${name}-${width}-exit.png`});
                    await page.evaluate(() => GMPitch3D.setPlaybackPaused(false));
                    await page.waitForFunction(() => __subState().current && !__subState().current.out.mesh.visible);
                    await page.evaluate(() => GMPitch3D.setPlaybackPaused(true));
                    const crossing = await page.evaluate(() => { const s=__subState();return {outside:s.current.out.mesh.position.x>s.edge,incoming:s.current.waiting.mesh.position.x,wait:s.current.waiting.waiting.x}; });
                    assert.ok(crossing.outside); assert.ok(crossing.incoming<=crossing.wait);
                    await page.locator('#pitch-3d-canvas canvas').screenshot({path:`/tmp/gm-subs-${name}-${width}-enter.png`});
                    await page.evaluate(() => GMPitch3D.setPlaybackPaused(false));
                    await page.waitForFunction(() => !__subState().current && __subState().players.some(p=>p.pid===90000000));
                    await pair(page,1);
                    await page.waitForFunction(() => !GMPitch3D.isSubstituting());
                    await page.waitForTimeout(150);
                    const ids = await page.evaluate(() => __subState().players.map(p=>p.pid));
                    assert.ok(ids.includes(90000000) && ids.includes(90000001)); outgoing.ids.forEach(id=>assert.ok(!ids.includes(id))); assert.equal(ids.length,outgoing.count);
                    await stage(page); // Reset/seek during an active pair must restore kickoff without orphan meshes.
                    await pair(page,0); await page.waitForTimeout(300);
                    await page.evaluate(() => GMCombiPitch.reset());
                    assert.equal(await page.evaluate(() => GMPitch3D.isSubstituting()),false);
                    await page.evaluate(() => { const input=document.getElementById('p3d-r'); input.value='35'; input.dispatchEvent(new Event('input')); });
                    await stage(page);
                    await pair(page,0);
                    await page.waitForTimeout(300);
                    await page.locator('#pitch-3d-canvas canvas').screenshot({path:`/tmp/gm-subs-${name}-${width}-rotated.png`});
                    await page.evaluate(() => GMCombiPitch.reset());
                    const colors = await page.evaluate(() => {
                        const s=__subState();s.renderer.render(s.scene,s.camera); const gl=s.renderer.getContext();
                        const pixels=new Uint8Array(gl.drawingBufferWidth*gl.drawingBufferHeight*4);gl.readPixels(0,0,gl.drawingBufferWidth,gl.drawingBufferHeight,gl.RGBA,gl.UNSIGNED_BYTE,pixels);
                        const colors=new Set();for(let i=0;i<pixels.length;i+=64) colors.add(`${pixels[i]},${pixels[i+1]},${pixels[i+2]}`);return colors.size;
                    });assert.ok(colors>100);
                    console.log(`PASS ${name} ${width}: reserves staged, exit before entry, GK, ordered pairs, pause/reset, canvas pixels`);
                }
                assert.deepEqual(errors,[]);
            } finally {await context.close();}
        }
        for (const mode of ['reduce','no-webgl']) {
            const context = await browser.newContext({viewport:{width:390,height:1000},serviceWorkers:'block',reducedMotion:mode==='reduce'?'reduce':'no-preference'});
            try {
                if (mode==='no-webgl') { await context.addInitScript(() => {
                    const original=HTMLCanvasElement.prototype.getContext;
                    HTMLCanvasElement.prototype.getContext=function(type,...args) {return /webgl/.test(type)?null:original.call(this,type,...args);};
                }); }
                const page=await context.newPage(), errors=[];
                page.on('pageerror',e=>errors.push(e.message));
                await page.route('**/pitch-3d.js*',r=>r.fulfill({contentType:'application/javascript',body}));
                await page.route('**/stream/**',r=>r.abort());
                await page.route('**/fixture/get-events?*',r=>r.abort());
                await login(page);
                for (const name of ['live','replay']) {
                    await page.goto(new URL(`/fixture/${name}?id=${process.env[`GM_E2E_${name.toUpperCase()}_FIXTURE_ID`]}`,base).href);
                    await page.waitForFunction(()=>window.GMPitch3D && window.GMCombiPitch && GMCombiPitch.lineups().home.players.length>0);
                    if(mode==='reduce') {await page.waitForFunction(()=>GMPitch3D.isActive());}
                    const applied=await page.evaluate(()=>{
                        if(window.pauseReplay) pauseReplay();
                        const old=GMCombiPitch.lineups().home.players[0];
                        const event={type:'substitution',sequence_version:1,batch_id:999,pair_index:0,team_side:'home',out:old.player_id,in:90000099,
                            sub_in:{player_id:90000099,name:'Accessible Reserve',number:99,position:'GK'}};
                        GMPitch3D.onEvent(event); GMCombiPitch.applySubstitution('home',old.player_id,event.sub_in);
                        return {staged:GMPitch3D.isSubstituting(),present:GMCombiPitch.lineups().home.players.some(p=>p.player_id===90000099)};
                    });
                    assert.equal(applied.staged,false);assert.equal(applied.present,true);
                    console.log(`PASS ${name} ${mode}: immediate authoritative swap, no staging`);
                }
                assert.deepEqual(errors,[]);
            } finally {await context.close();}
        }
    } finally {await browser.close();}
})().catch(e=>{console.error(e.stack);process.exitCode=1;});
