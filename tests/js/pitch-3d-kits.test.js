'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');
const source = fs.readFileSync(require('node:path').resolve(__dirname,'../../web/bundles/fixture/pitch-3d.js'),'utf8');
function load() {
    const home={kit:{kit_left:'#DC2626',kit_right:'#FFFFFF',number_color:'#111827'},
        goalkeeper_kit:{body:'#DB2777',shine:'#F9A8D4',number_color:'#FFFFFF'}};
    const win={location:{search:''},localStorage:{getItem:()=>null},GMCombiPitch:{lineups:()=>({home})}};
    vm.runInNewContext(source.replace('    w.GMPitch3D = {','    w.__kit = playerKit; w.__svg = playerSvg;\n    w.GMPitch3D = {'),{
        window:win,document:{readyState:'loading',addEventListener(){}}
    });return {win,home};
}
test('server palette uses separate panels and dedicated goalkeeper palette',()=>{
    const {win}=load();const kit=win.__kit({side:'home',gk:false});
    assert.equal(kit.left,'#DC2626');assert.equal(kit.right,'#FFFFFF');
    const svg=decodeURIComponent(win.__svg(kit,10));
    assert.match(svg, /offset="50%" stop-color="#DC2626"/);
    assert.match(svg, /offset="50%" stop-color="#FFFFFF"/);
    assert.match(svg, /paint-order="stroke fill"/);
    assert.equal(win.__kit({side:'home',gk:true}).left,'#DB2777');
    assert.equal(win.__kit({side:'home',gk:true}).right,'#DB2777');
});
test('invalid colors and jersey number cannot inject SVG',()=>{
    const {win,home}=load();home.kit.kit_left='"><script>';home.kit.number_color='url(javascript:bad)';
    const svg=decodeURIComponent(win.__svg(win.__kit({side:'home'}),'<script>'));
    assert.doesNotMatch(svg,/script|javascript/);
});
