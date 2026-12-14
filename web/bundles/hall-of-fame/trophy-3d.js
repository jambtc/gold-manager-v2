(function () {
    'use strict';
    document.querySelectorAll('.honour-filters [name="country"], .honour-filters [name="tier"], .honour-filters [name="group"]').forEach(function (control) {
        control.addEventListener('change', function () { var select = control.form.querySelector('[name="series"]'); if (select) { select.value = ''; } });
    });
    var host = document.getElementById('honour-stage');
    if (!host) { return; }
    function fallback() {
        host.classList.remove('is-ready');
        host.querySelector('.honour-tools').hidden = true;
    }
    function init() {
        var T = window.THREE, renderer;
        try { renderer = new T.WebGLRenderer({ antialias: true, alpha: false, preserveDrawingBuffer: true }); }
        catch (error) { fallback(); return; }
        renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
        renderer.outputEncoding = T.sRGBEncoding;
        renderer.toneMapping = T.ACESFilmicToneMapping;
        renderer.toneMappingExposure = 1;
        renderer.shadowMap.enabled = true;
        renderer.shadowMap.type = T.PCFSoftShadowMap;
        var scene = new T.Scene(); scene.background = new T.Color('#111922');
        var camera = new T.PerspectiveCamera(36, 1, .1, 80);
        var kind = host.dataset.kind, tier = Number(host.dataset.tier), trophy = new T.Group();
        scene.add(trophy);
        // Original studio reflection panels, generated locally; no external textures or logos.
        var faces = Array.from({ length: 6 }, function (_, i) {
            var c = document.createElement('canvas'); c.width = c.height = 128;
            var ctx = c.getContext('2d');
            ctx.fillStyle = i === 2 ? '#e2e8ef' : '#677888'; ctx.fillRect(0, 0, 128, 128);
            ctx.fillStyle = '#ffffff'; ctx.fillRect(22, 0, 18, 128); ctx.fillRect(90, 0, 10, 128);
            ctx.fillStyle = '#1e2b38'; ctx.fillRect(44, 0, 34, 128);
            return c;
        });
        var env = new T.CubeTexture(faces); env.needsUpdate = true; scene.environment = env;
        var metalColor = kind === 'league' && tier === 3 ? '#c68c62' : (kind === 'league' && tier === 1 ? '#e3bc61' : '#d8e0e5');
        var metal = new T.MeshStandardMaterial({ color: metalColor, metalness: .95, roughness: .2, envMapIntensity: 1.4 });
        var gold = new T.MeshStandardMaterial({ color: '#f3ce7b', metalness: .85, roughness: .25 });
        var stone = new T.MeshStandardMaterial({ color: '#263238', metalness: .15, roughness: .38 });
        var enamel = new T.MeshStandardMaterial({ color: kind === 'national' ? '#a61d37' : '#147d85', metalness: .3, roughness: .25 });
        function mesh(geometry, material, x, y, z) {
            var m = new T.Mesh(geometry, material); m.position.set(x || 0, y || 0, z || 0);
            m.castShadow = m.receiveShadow = true; trophy.add(m); return m;
        }
        function ring(radius, y, tube, material) {
            var r = mesh(new T.TorusGeometry(radius, tube || .045, 12, 96), material || metal, 0, y, 0);
            r.rotation.x = Math.PI / 2;
        }
        mesh(new T.CylinderGeometry(1.05, 1.12, .32, 64), stone, 0, .19, 0);
        mesh(new T.CylinderGeometry(.95, 1.05, .14, 64), metal, 0, .42, 0);
        mesh(new T.CylinderGeometry(.68, .78, .43, 64), stone, 0, .68, 0);
        ring(.76, .5, .035, gold); ring(.68, .9, .035, gold);
        // Front plaque and rivets make the base legible at mobile viewing distance.
        mesh(new T.BoxGeometry(.7, .2, .035), gold, 0, .67, .74);
        [-.28, .28].forEach(function (x) { mesh(new T.SphereGeometry(.018, 8, 8), stone, x, .67, .765); });
        var profile;
        if (kind === 'champions') {
            profile = [[.32, .94], [.43, 1.15], [.55, 1.5], [.82, 1.8], [1.04, 2.3], [1.19, 3.1], [1.3, 4.3], [1.23, 4.37], [1.15, 3.2], [.94, 2.35], [.7, 1.9], [.45, 1.6]];
        } else if (kind === 'national') {
            profile = [[.38, .94], [.45, 1.06], [.19, 1.45], [.22, 2.1], [.65, 2.3], [1.05, 2.9], [1.16, 3.6], [1.08, 3.65], [.96, 3.0], [.54, 2.4], [.19, 2.22]];
        } else {
            profile = [[.36, .94], [.5, 1.13], [.26, 1.45], [.27, 1.95], [.64, 2.12], [.9, 2.6], [1.02, 3.7], [.94, 3.75], [.82, 2.7], [.54, 2.25], [.25, 2.07]];
        }
        mesh(new T.LatheGeometry(profile.map(function (p) { return new T.Vector2(p[0], p[1]); }), 96), metal);
        var rimY = kind === 'champions' ? 4.33 : (kind === 'national' ? 3.62 : 3.72);
        var rimR = kind === 'champions' ? 1.27 : (kind === 'national' ? 1.12 : .98);
        ring(rimR, rimY, .06); ring(.47, 1.1, .055, gold);
        [-1, 1].forEach(function (side) {
            var pts = kind === 'champions' ? [[1.12, 4.05], [1.8, 4.7], [2.02, 4.35], [1.9, 3.4], [1.2, 2.35]]
                : [[rimR * .95, rimY - .15], [1.65, rimY + .15], [1.75, rimY - .65], [.84, 2.45]];
            var path = new T.CatmullRomCurve3(pts.map(function (p) { return new T.Vector3(side * p[0], p[1], 0); }));
            mesh(new T.TubeGeometry(path, 64, kind === 'champions' ? .12 : .085, 12, false), metal);
        });
        if (kind === 'league') {
            for (var i = 0; i < 16; i++) {
                var a = i * Math.PI / 8;
                var flute = mesh(new T.CylinderGeometry(.025, .025, .72, 8), gold, Math.cos(a) * .92, 3.27, Math.sin(a) * .92);
                flute.rotation.z = -Math.cos(a) * .08; flute.rotation.x = Math.sin(a) * .08;
            }
            mesh(new T.CylinderGeometry(.31, .31, .1, 48), enamel, 0, 1.55, 0);
        } else if (kind === 'national') {
            mesh(new T.CylinderGeometry(.22, .22, .4, 48), enamel, 0, 1.72, 0);
            ring(.23, 1.5, .025, gold); ring(.23, 1.94, .025, gold);
        }
        scene.add(new T.HemisphereLight('#edf5ff', '#605248', .6));
        function light(color, power, x, y, z) {
            var l = new T.DirectionalLight(color, power); l.position.set(x, y, z); scene.add(l); return l;
        }
        var key = light('#fff4d7', 1.8, -5, 8, 6); key.castShadow = true;
        key.shadow.mapSize.set(1024, 1024); key.shadow.camera.left = key.shadow.camera.bottom = -7;
        key.shadow.camera.right = key.shadow.camera.top = 7; key.shadow.bias = -.001;
        light('#c6eaff', .9, 5, 5, -2); light('#ffffff', .5, 0, 3, 7);
        var floor = new T.Mesh(new T.PlaneGeometry(100, 100), new T.MeshStandardMaterial({ color: '#070c10', roughness: 1, metalness: 0, envMapIntensity: 0 }));
        floor.rotation.x = -Math.PI / 2; floor.receiveShadow = true; scene.add(floor);
        host.insertBefore(renderer.domElement, host.firstChild);
        renderer.domElement.tabIndex = 0; renderer.domElement.setAttribute('aria-label', host.querySelector('img').alt);
        var zoom = 1, rotating = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var visible = true, disposed = false, frameId = 0, last = 0;
        function resize() {
            var width = host.clientWidth, height = host.clientHeight;
            if (!width || !height || disposed) { return; }
            renderer.setSize(width, height, false); camera.aspect = width / height;
            var distance = Math.max(11.8, 8 / camera.aspect) * zoom;
            camera.position.set(0, 3.6, distance); camera.lookAt(0, 2.25, 0); camera.updateProjectionMatrix();
        }
        function frame(time) {
            if (disposed || !visible) { frameId = 0; return; }
            if (rotating && last) { trophy.rotation.y += Math.min((time - last) / 1000, .05) * .22; }
            last = time; renderer.render(scene, camera); frameId = requestAnimationFrame(frame);
        }
        var observer = new ResizeObserver(resize); observer.observe(host); resize();
        var intersection = new IntersectionObserver(function (entries) {
            visible = entries[0].isIntersecting; last = 0;
            if (visible && !frameId) { frameId = requestAnimationFrame(frame); }
        }); intersection.observe(host);
        var startX = null, startRotation = 0;
        renderer.domElement.addEventListener('pointerdown', function (event) { startX = event.clientX; startRotation = trophy.rotation.y; });
        renderer.domElement.addEventListener('pointermove', function (event) {
            if (startX !== null && event.buttons) { trophy.rotation.y = startRotation + (event.clientX - startX) * .012; }
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (name) { renderer.domElement.addEventListener(name, function () { startX = null; }); });
        renderer.domElement.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') { trophy.rotation.y += event.key === 'ArrowLeft' ? -.15 : .15; event.preventDefault(); }
            if (event.key === 'ArrowUp' || event.key === 'ArrowDown') { zoom = Math.max(.9, Math.min(1.35, zoom + (event.key === 'ArrowUp' ? -.05 : .05))); resize(); event.preventDefault(); }
        });
        var toggle = document.getElementById('trophy-motion');
        function motionState() {
            toggle.setAttribute('aria-pressed', rotating ? 'false' : 'true');
            toggle.querySelector('i').className = rotating ? 'bi bi-pause' : 'bi bi-play';
            toggle.title = rotating ? toggle.dataset.pause : toggle.dataset.play;
            toggle.setAttribute('aria-label', toggle.title);
        }
        toggle.addEventListener('click', function () { rotating = !rotating; motionState(); }); motionState();
        document.getElementById('trophy-reset').addEventListener('click', function () { trophy.rotation.y = 0; zoom = 1; resize(); });
        renderer.domElement.addEventListener('webglcontextlost', function (event) { event.preventDefault(); dispose(); fallback(); });
        function dispose() {
            if (disposed) { return; } disposed = true; cancelAnimationFrame(frameId); observer.disconnect(); intersection.disconnect();
            scene.traverse(function (node) { if (node.geometry) { node.geometry.dispose(); } if (node.material) { node.material.dispose(); } });
            env.dispose(); renderer.dispose(); renderer.domElement.remove();
        }
        window.addEventListener('pagehide', dispose, { once: true });
        renderer.render(scene, camera); host.querySelector('.honour-tools').hidden = false;
        host.classList.add('is-ready'); frameId = requestAnimationFrame(frame);
    }
    if (window.THREE) { init(); } else { fallback(); }
}());
