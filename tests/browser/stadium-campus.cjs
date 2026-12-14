// Actual authenticated routes plus explicit visual-level fixtures; no database writes.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.GM_PLAYWRIGHT_MODULE || 'playwright');
const base = new URL(process.env.GM_E2E_URL || 'http://localhost:30203');
assert.ok(['localhost', '127.0.0.1', '[::1]'].includes(base.hostname), 'Local instance only');
assert.ok(process.env.GM_E2E_USERNAME && process.env.GM_E2E_PASSWORD, 'Dedicated account required');
const output = '/tmp/gm-stadium-campus';
fs.mkdirSync(output, { recursive: true, mode: 0o700 });

const hook = `
    window.__campusCheck = function () {
        scene.updateMatrixWorld(true); camera.updateMatrixWorld(true);
        var clipped = 0, meshes = 0;
        scene.traverse(function (mesh) {
            if (!mesh.isMesh) return;
            meshes++;
            var box = new w.THREE.Box3().setFromObject(mesh);
            [box.min.x, box.max.x].forEach(function(x) {
                [box.min.y, box.max.y].forEach(function(y) {
                    [box.min.z, box.max.z].forEach(function(z) {
                        var p = new w.THREE.Vector3(x,y,z).project(camera);
                        if (Math.abs(p.x)>1 || Math.abs(p.y)>1 || Math.abs(p.z)>1) clipped++;
                    });
                });
            });
        });
        return { clipped: clipped, meshes: meshes,
            seats: scene.children.filter(function(n) {return n.name==='stadium:seat-pans';}).reduce(function(sum,n){return sum+n.count;},0),
            facadeWindows: scene.children.find(function(n) {return n.name==='stadium:facade-windows';}).count,
            shadows: renderer.shadowMap.enabled,
            calls: renderer.info.render.calls, triangles: renderer.info.render.triangles,
            infrastructure: scene.children.filter(function(n) {return n.name.indexOf('infrastructure:')===0;})
                .map(function(n) {return {name:n.name, level:n.userData.level, meshes:n.children.length, scale:n.scale.x};}) };
    };
`;

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.GM_CHROMIUM_PATH || undefined,
        args: ['--enable-unsafe-swiftshader'] });
    try {
        for (const width of [1440, 390]) {
            const context = await browser.newContext({ viewport: {width, height:1000}, serviceWorkers:'block' });
            try {
                const page = await context.newPage();
                const errors = [];
                page.on('pageerror', e => errors.push(e.message));
                for (const route of ['/stadium/view', '/club-infrastructure/index']) {
                    await page.goto(new URL(route, base).href);
                    assert.equal(new URL(page.url()).pathname, '/site/login', 'Anonymous denied');
                }
                await page.locator('[name="LoginForm[username]"]').fill(process.env.GM_E2E_USERNAME);
                await page.locator('[name="LoginForm[password]"]').fill(process.env.GM_E2E_PASSWORD);
                await Promise.all([page.waitForURL(u => u.pathname !== '/site/login'), page.locator('[name="login-button"]').click()]);
                let firstMeshCount;
                let firstFacilities;
                for (const stage of ['actual', 'min', 'mid', 'max']) {
                    await page.route('**/stadium-3d.js*', async route => {
                        const response = await route.fetch();
                        let source = await response.text();
                        assert.ok(source.includes('    function wire() {'), 'Current served renderer hook');
                        source = source.replace('    function wire() {', hook + '    function wire() {');
                        if (stage !== 'actual') {
                            const preview = `function preview() {
                                window.GM_STADIUM_LEVEL = ${stage === 'min' ? 1 : stage === 'mid' ? 3 : 6};
                                Object.keys(window.GM_STADIUM_AMENITIES).forEach(function(k) {window.GM_STADIUM_AMENITIES[k]=${stage === 'min' ? 1 : stage === 'mid' ? 2 : 3};});
                                Object.values(window.GM_STADIUM_INFRASTRUCTURE).forEach(function(n) {
                                    n.level = ${stage === 'min' ? '1' : stage === 'mid' ? 'Math.ceil(n.maxLevel/2)' : 'n.maxLevel'};
                                });
                            } if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',preview);else preview();\n`;
                            source = preview + source;
                        }
                        await route.fulfill({response, body:source});
                    });
                    const response = await page.goto(new URL('/stadium/view', base).href);
                    assert.ok(response.ok());
                    await page.waitForFunction(() => window.__campusCheck && document.querySelector('#stadium-3d-canvas canvas'), null, {timeout:30000});
                    assert.equal(await page.locator('canvas').count(), 1, 'Single shared canvas');
                    assert.equal(await page.locator('.infra-3d-wrap,#stadium-2d,#stadium-3d-toggle').count(), 0);
                    assert.equal(await page.locator('#club-facilities').count(), 1);
                    assert.equal(await page.locator('#stadium-main-column #stadium-3d-canvas').count(), 1);
                    assert.equal(await page.locator('#stadium-main-column #stadium-ticket-prices').count(), 1);
                    for (const id of ['stadium-expansion', 'stadium-rename', 'stadium-maintenance']) {
                        assert.equal(await page.locator(`#stadium-management-column #${id}`).count(), 1, `${id}: right column`);
                    }
                    const main = await page.locator('#stadium-main-column').boundingBox();
                    const management = await page.locator('#stadium-management-column').boundingBox();
                    if (width >= 992) {
                        assert.ok(management.x >= main.x + main.width - 1, 'Management beside stadium');
                        assert.ok(Math.abs(management.y - main.y) < 2, 'Columns aligned at top');
                    } else {
                        assert.ok(management.y >= main.y + main.height - 1, 'Mobile columns stacked');
                    }
                    const data = await page.evaluate(() => ({levels:window.GM_STADIUM_INFRASTRUCTURE, check:window.__campusCheck()}));
                    assert.equal(Object.keys(data.levels).length, 6, 'Six facilities from server');
                    assert.equal(data.check.clipped, 0, 'All geometry fits camera');
                    assert.ok(data.check.seats > 1000, 'Actual instanced seats, not a facade texture');
                    assert.equal(data.check.facadeWindows, 84, 'Instanced facade windows');
                    assert.equal(data.check.shadows, true, 'Real shadow rendering');
                    assert.ok(data.check.calls < 1000 && data.check.triangles < 1000000, 'Bounded static render budget');
                    assert.equal(data.check.infrastructure.length, Object.values(data.levels).filter(n=>n.level>0).length);
                    if (stage === 'min') { firstMeshCount = data.check.meshes; firstFacilities = data.check.infrastructure; }
                    if (stage === 'max') {
                        assert.ok(data.check.meshes > firstMeshCount, 'Higher levels add detail');
                        data.check.infrastructure.forEach(n => {
                            const first = firstFacilities.find(f=>f.name===n.name);
                            assert.ok(n.meshes>first.meshes && n.scale>first.scale, `${n.name}: growth and details`);
                        });
                    }
                    const png = await page.locator('#stadium-3d-canvas canvas').screenshot({path:`${output}/${stage}-${width}.png`});
                    const colors = await page.evaluate(async encoded => {
                        const bitmap = await createImageBitmap(new Blob([Uint8Array.from(atob(encoded), c=>c.charCodeAt(0))], {type:'image/png'}));
                        const canvas=document.createElement('canvas'); canvas.width=bitmap.width; canvas.height=bitmap.height;
                        const ctx=canvas.getContext('2d'); ctx.drawImage(bitmap,0,0); bitmap.close();
                        const pixels=ctx.getImageData(0,0,canvas.width,canvas.height).data; const unique=new Set();
                        for(let i=0;i<pixels.length;i+=16)unique.add(`${pixels[i]},${pixels[i+1]},${pixels[i+2]}`);
                        return unique.size;
                    }, png.toString('base64'));
                    assert.ok(colors>100, 'Nonblank rendered pixels');
                    assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth), false);
                    assert.deepEqual(errors, []);
                    if (stage === 'actual') await page.screenshot({path:`${output}/page-${width}.png`, fullPage:true});
                    await page.setViewportSize({width:width===390?430:1280,height:900});
                    assert.equal(await page.evaluate(()=>window.__campusCheck().clipped),0,'Camera fits after resize');
                    await page.setViewportSize({width,height:1000});
                    console.log(`PASS ${stage} ${width}: ${data.check.infrastructure.length} facilities, ${data.check.seats} seats, ${data.check.calls} draw calls, all framed, pixels, resize`);
                    await page.unroute('**/stadium-3d.js*');
                }
                await page.goto(new URL('/club-infrastructure/index',base).href);
                assert.equal(new URL(page.url()).pathname,'/stadium/view');
                assert.equal(new URL(page.url()).hash,'#club-facilities');
                const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
                const param = await page.locator('meta[name="csrf-param"]').getAttribute('content');
                for (const route of ['/club-infrastructure/build?type=medical_center','/club-infrastructure/repair?id=2147483647']) {
                    assert.equal((await context.request.post(new URL(route,base).href,{form:{},maxRedirects:0})).status(),400,'Missing CSRF rejected');
                    assert.equal((await context.request.get(new URL(route,base).href,{maxRedirects:0})).status(),405,'Mutation GET rejected');
                }
                for (const route of ['/club-infrastructure/build?type=unknown','/club-infrastructure/repair?id=2147483647']) {
                    assert.equal((await context.request.post(new URL(route,base).href,{form:{[param]:csrf},maxRedirects:0})).status(),404,'Unknown resource rejected');
                }
                console.log(`PASS ${width}: legacy redirect, anonymous denial, CSRF, methods, invalid type/resource`);
                await page.route('**/club-infrastructure-3d.js*', route => route.abort());
                await page.goto(new URL('/stadium/view', base).href);
                await page.waitForFunction(() => document.getElementById('stadium-3d-canvas').textContent.includes('3D non disponibile'));
                assert.equal(await page.locator('#stadium-3d-canvas canvas').count(), 0);
                assert.equal(await page.locator('#club-facilities').count(), 1, 'Management available if renderer fails');
                assert.deepEqual(errors, []);
                console.log(`PASS ${width}: missing builder fallback; management remains available`);
            } finally {await context.close();}
        }
    } finally {await browser.close();}
})().catch(e=>{console.error(e.message);process.exitCode=1;});
