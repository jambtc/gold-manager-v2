// Local routes and login; synthetic presentation-only substitutions, no DB mutation.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const {chromium}=require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base=new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost','127.0.0.1','[::1]'].includes(base.hostname));
const source=fs.readFileSync(path.resolve(__dirname,'../../web/bundles/fixture/pitch-3d.js'),'utf8');
const body=source.replace('    w.GMPitch3D = {','    w.__kits = function () {return {players:playerMeshes,waiting:subWaiting,renderer:renderer,scene:scene,camera:camera};};\n    w.GMPitch3D = {');
async function inspect(page) {
    await page.waitForFunction(()=>window.__kits && __kits().players.length>0 && __kits().players.every(p=>p.mesh.children[0].material.map.image));
    const result=await page.evaluate(()=>{
        const teams=GMCombiPitch.lineups(), s=__kits();
        const crests=[];
        for(const side of ['home','away']) for(const panel of ['left','right']) {
            for(const path of document.querySelectorAll(`[data-match-crest="${side}"] [data-crest-panel="${panel}"]`)) {
                crests.push({actual:path.getAttribute('fill'),expected:teams[side].kit['crest_'+panel]});
            }
        }
        const samples=s.players.map(p=>{
            const expected=p.gk?teams[p.side].goalkeeper_kit:teams[p.side].kit;
            const img=p.mesh.children[0].material.map.image;
            const c=document.createElement('canvas');c.width=118;c.height=129;
            const ctx=c.getContext('2d');ctx.drawImage(img,0,0,118,129);
            function sample(x) {const rgb=ctx.getImageData(Math.round(x/44*118),Math.round(34/48*129),1,1).data;
                return '#'+[...rgb].slice(0,3).map(v=>v.toString(16).padStart(2,'0')).join('').toUpperCase();}
            return {left:sample(18),right:sample(26),expectedLeft:p.gk?expected.body:expected.kit_left,
                expectedRight:p.gk?expected.body:expected.kit_right};
        });
        s.renderer.render(s.scene,s.camera);const gl=s.renderer.getContext();
        const pixels=new Uint8Array(gl.drawingBufferWidth*gl.drawingBufferHeight*4);
        gl.readPixels(0,0,gl.drawingBufferWidth,gl.drawingBufferHeight,gl.RGBA,gl.UNSIGNED_BYTE,pixels);
        const colors=new Set();for(let i=0;i<pixels.length;i+=64) colors.add(`${pixels[i]},${pixels[i+1]},${pixels[i+2]}`);
        return {samples,crests,colors:colors.size};
    });
    assert.ok(result.colors>100);
    assert.equal(result.crests.length,8);result.crests.forEach(p=>assert.equal(p.actual,p.expected));
    result.samples.forEach(p=>{assert.equal(p.left,p.expectedLeft.toUpperCase());assert.equal(p.right,p.expectedRight.toUpperCase());});
}
(async()=>{
    const browser=await chromium.launch({executablePath:process.env.GM_CHROMIUM_PATH || undefined,args:['--enable-unsafe-swiftshader']});
    try {
        for(const width of [1440,390]) {
            const context=await browser.newContext({viewport:{width,height:1000},serviceWorkers:'block'});
            try {
                const page=await context.newPage(),errors=[];
                page.on('pageerror',e=>errors.push(e.message));
                await page.route('**/pitch-3d.js*',r=>r.fulfill({contentType:'application/javascript',body}));
                await page.route('**/stream/**',r=>r.abort());
                await page.route('**/fixture/get-events?*',r=>r.abort());
                await page.goto(new URL('/site/login',base).href);
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(u=>u.pathname!='/site/login'),page.locator('[name="login-button"]').click()]);
                for(const name of ['live','replay','public']) {
                    const id=process.env[`GM_E2E_${name.toUpperCase()}_FIXTURE_ID`];
                    const url=name==='public'?'/public/replay':`/fixture/${name}?id=${id}`;
                    if(name!=='public') assert.match(id || '',/^[1-9][0-9]*$/);
                    const response=await page.goto(new URL(url,base).href);assert.ok(response.ok());
                    await inspect(page);
                    await page.evaluate(()=>{if(window.pauseReplay) pauseReplay();document.getElementById('p3d-reset').click();});
                    await page.locator('#pitch-3d-canvas canvas').screenshot({path:`/tmp/gm-kits-${name}-${width}.png`});
                    await page.evaluate(()=>{const input=document.getElementById('p3d-r');input.value='35';input.dispatchEvent(new Event('input'));});
                    await inspect(page);
                    await page.locator('#pitch-3d-canvas canvas').screenshot({path:`/tmp/gm-kits-${name}-${width}-rotated.png`});
                    await page.evaluate(()=>{
                        GMPitch3D.setPlaybackPaused(false);
                        const p=__kits().players.find(p=>p.side==='home' && p.gk);
                        window.__kitPair={type:'substitution',sequence_version:1,batch_id:280,pair_index:0,team_side:p.side,out:p.pid,in:90000280,
                            sub_in:{player_id:90000280,name:'Keeper Reserve',number:80,position:'GK'}};
                        GMPitch3D.onEvent(__kitPair);GMCombiPitch.applySubstitution('home',p.pid,__kitPair.sub_in);
                    });
                    await page.waitForFunction(()=>!GMPitch3D.isSubstituting());await page.waitForTimeout(100);
                    await inspect(page);
                    await page.evaluate(()=>GMCombiPitch.reset());await inspect(page);
                    console.log(`PASS ${name} ${width}: actual jersey pixels match server palette, GK/substitute/reset, rotated canvas`);
                }
                assert.deepEqual(errors,[]);
            } finally {await context.close();}
        }
    } finally {await browser.close();}
})().catch(e=>{console.error(e.stack);process.exitCode=1;});
