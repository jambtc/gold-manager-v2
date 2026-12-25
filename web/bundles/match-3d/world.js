/* World: renderer, sky, pitch, goals, stadium, light, ball. Pitch is 105 x 68 m,
 * length on X (home attacks +X), width on Z, Y up, 1 unit = 1 metre. */
(function (w) {
    'use strict';
    var T = w.THREE;
    var L = 105, W = 68;

    function isSmallScreen() {
        return Math.min(w.innerWidth, w.innerHeight) < 700 || /Mobi|Android|iPhone/i.test(w.navigator.userAgent);
    }

    function makeRenderer(container) {
        var small = isSmallScreen();
        var r = new T.WebGLRenderer({ antialias: true, powerPreference: 'high-performance' });
        r.setPixelRatio(Math.min(w.devicePixelRatio || 1, small ? 1.6 : 2));
        r.setSize(container.clientWidth, container.clientHeight);
        r.outputEncoding = T.sRGBEncoding;
        r.toneMapping = T.ACESFilmicToneMapping;
        r.toneMappingExposure = 1.05;
        r.shadowMap.enabled = true;
        // PCF (not PCFSoft) honours shadow.radius in r128: softer, less cut-out shadows
        r.shadowMap.type = T.PCFShadowMap;
        r.physicallyCorrectLights = false;
        container.appendChild(r.domElement);
        return r;
    }

    function canvas(wd, ht) {
        var c = document.createElement('canvas');
        c.width = wd; c.height = ht;
        return c;
    }

    // Sky: vertical gradient dome with a soft sun glow.
    function makeSky(scene, sunDir) {
        var geo = new T.SphereGeometry(900, 32, 16);
        var mat = new T.ShaderMaterial({
            side: T.BackSide, depthWrite: false, fog: false,
            uniforms: {
                top: { value: new T.Color(0x2f67c2) }, horizon: { value: new T.Color(0xa9c8e8) },
                ground: { value: new T.Color(0x2b3a2c) }, sun: { value: sunDir.clone().normalize() },
                glow: { value: 1 }
            },
            vertexShader: 'varying vec3 vDir; void main(){ vDir = normalize(position); gl_Position = projectionMatrix * modelViewMatrix * vec4(position,1.0); }',
            fragmentShader: [
                'uniform vec3 top; uniform vec3 horizon; uniform vec3 ground; uniform vec3 sun; uniform float glow; varying vec3 vDir;',
                'void main(){',
                '  float h = vDir.y;',
                '  vec3 c = h > 0.0 ? mix(horizon, top, pow(clamp(h,0.0,1.0), 0.55)) : mix(horizon, ground, clamp(-h*4.0,0.0,1.0));',
                '  float s = max(dot(normalize(vDir), sun), 0.0);',
                '  c += vec3(1.0,0.93,0.8) * (pow(s, 600.0) * 2.5 + pow(s, 12.0) * 0.18) * glow;',
                '  gl_FragColor = vec4(c, 1.0);',
                '}'
            ].join('\n')
        });
        var sky = new T.Mesh(geo, mat);
        sky.renderOrder = -1;
        scene.add(sky);
        return sky;
    }

    // Grass: mown stripes across the length, low-frequency tone patches, fine blade noise, and
    // the markings drawn at true FIFA dimensions. One canvas texture, generated in the browser.
    function pitchTexture(maxAniso) {
        var pad = 6;                         // metres of grass around the lines
        var gw = L + pad * 2, gh = W + pad * 2;
        var ppm = 20;                        // pixels per metre
        var c = canvas(Math.round(gw * ppm), Math.round(gh * ppm));
        var g = c.getContext('2d');
        var X = function (m) { return (m + pad) * ppm; };
        var Y = function (m) { return (m + pad) * ppm; };
        // base + stripes (12 bands inside the field, continuing into the run-off)
        var stripe = L / 12;
        for (var i = -2; i < 14; i++) {
            g.fillStyle = (i % 2 === 0) ? '#3f7d33' : '#356f2b';
            g.fillRect(X(i * stripe), 0, stripe * ppm + 1, c.height);
        }
        // tone patches
        for (var p = 0; p < 140; p++) {
            var px = Math.random() * c.width, py = Math.random() * c.height, pr = (3 + Math.random() * 10) * ppm;
            var grd = g.createRadialGradient(px, py, 0, px, py, pr);
            var dark = Math.random() < 0.5;
            grd.addColorStop(0, dark ? 'rgba(20,40,10,0.10)' : 'rgba(150,190,90,0.07)');
            grd.addColorStop(1, 'rgba(0,0,0,0)');
            g.fillStyle = grd;
            g.fillRect(px - pr, py - pr, pr * 2, pr * 2);
        }
        // wear in the goal mouths and centre
        [[0, W / 2, 7], [L, W / 2, 7], [L / 2, W / 2, 5]].forEach(function (s) {
            var grd = g.createRadialGradient(X(s[0]), Y(s[1]), 0, X(s[0]), Y(s[1]), s[2] * ppm);
            grd.addColorStop(0, 'rgba(120,110,60,0.22)');
            grd.addColorStop(1, 'rgba(120,110,60,0)');
            g.fillStyle = grd;
            g.fillRect(X(s[0]) - s[2] * ppm, Y(s[1]) - s[2] * ppm, s[2] * 2 * ppm, s[2] * 2 * ppm);
        });
        // blade noise
        var img = g.getImageData(0, 0, c.width, c.height), d = img.data;
        for (var k = 0; k < d.length; k += 4) {
            var n = (Math.random() - 0.5) * 18;
            d[k] += n * 0.6; d[k + 1] += n; d[k + 2] += n * 0.4;
        }
        g.putImageData(img, 0, 0);
        // markings
        g.strokeStyle = 'rgba(245,248,240,0.92)';
        g.lineWidth = 0.12 * ppm;
        g.lineCap = 'round';
        var rect = function (x, y, wd, ht) { g.strokeRect(X(x), Y(y), wd * ppm, ht * ppm); };
        var line = function (x1, y1, x2, y2) { g.beginPath(); g.moveTo(X(x1), Y(y1)); g.lineTo(X(x2), Y(y2)); g.stroke(); };
        var arc = function (x, y, r, a0, a1) { g.beginPath(); g.arc(X(x), Y(y), r * ppm, a0, a1); g.stroke(); };
        var spot = function (x, y, r) { g.beginPath(); g.arc(X(x), Y(y), r * ppm, 0, Math.PI * 2); g.fillStyle = g.strokeStyle; g.fill(); };
        rect(0, 0, L, W);
        line(L / 2, 0, L / 2, W);
        arc(L / 2, W / 2, 9.15, 0, Math.PI * 2);
        spot(L / 2, W / 2, 0.22);
        [0, 1].forEach(function (side) {
            var x0 = side ? L : 0, s = side ? -1 : 1;
            rect(side ? L - 16.5 : 0, W / 2 - 20.16, 16.5, 40.32);
            rect(side ? L - 5.5 : 0, W / 2 - 9.16, 5.5, 18.32);
            spot(x0 + s * 11, W / 2, 0.2);
            var a = Math.acos(5.5 / 9.15);
            if (side) { arc(L - 11, W / 2, 9.15, Math.PI - a, Math.PI + a); } else { arc(11, W / 2, 9.15, -a, a); }
        });
        [[0, 0, 0, Math.PI / 2], [L, 0, Math.PI / 2, Math.PI], [L, W, Math.PI, Math.PI * 1.5], [0, W, Math.PI * 1.5, Math.PI * 2]].forEach(function (q) {
            arc(q[0], q[1], 1, q[2], q[3]);
        });
        var tex = new T.CanvasTexture(c);
        tex.encoding = T.sRGBEncoding;
        tex.anisotropy = maxAniso;
        tex.generateMipmaps = true;
        tex.minFilter = T.LinearMipmapLinearFilter;
        return { tex: tex, width: gw, height: gh };
    }

    function makePitch(scene, renderer) {
        var pt = pitchTexture(renderer.capabilities.getMaxAnisotropy());
        var mat = new T.MeshStandardMaterial({ map: pt.tex, roughness: 0.92, metalness: 0 });
        var ground = new T.Mesh(new T.PlaneGeometry(pt.width, pt.height), mat);
        ground.rotation.x = -Math.PI / 2;
        ground.receiveShadow = true;
        scene.add(ground);
        // outer apron (track around the run-off) so the stadium does not float
        var apron = new T.Mesh(new T.PlaneGeometry(190, 150), new T.MeshStandardMaterial({ color: 0x2c5626, roughness: 1 }));
        apron.rotation.x = -Math.PI / 2;
        apron.position.y = -0.02;
        apron.receiveShadow = true;
        scene.add(apron);
        ground.userData.apron = apron;
        return ground;
    }

    function netTexture() {
        var c = canvas(64, 64), g = c.getContext('2d');
        g.strokeStyle = 'rgba(255,255,255,0.9)';
        g.lineWidth = 2;
        g.beginPath();
        for (var i = 0; i <= 64; i += 16) { g.moveTo(i, 0); g.lineTo(i, 64); g.moveTo(0, i); g.lineTo(64, i); }
        g.stroke();
        var t = new T.CanvasTexture(c);
        t.wrapS = t.wrapT = T.RepeatWrapping;
        return t;
    }

    // Goal at x = side * L/2: posts 7.32 m apart, 2.44 m high, net 2 m deep sloping to the ground.
    function makeGoal(scene, side) {
        var g = new T.Group();
        var post = new T.MeshStandardMaterial({ color: 0xf6f7f4, roughness: 0.35, metalness: 0.1 });
        var r = 0.06, hw = 3.66, h = 2.44, depth = 2.0;
        var cyl = function (len) { var m = new T.Mesh(new T.CylinderGeometry(r, r, len, 12), post); m.castShadow = true; return m; };
        var p1 = cyl(h); p1.position.set(0, h / 2, -hw);
        var p2 = cyl(h); p2.position.set(0, h / 2, hw);
        var bar = cyl(hw * 2 + r * 2); bar.rotation.x = Math.PI / 2; bar.position.set(0, h, 0);
        g.add(p1, p2, bar);
        var tex = netTexture();
        var netMat = function (rx, ry) {
            var t = tex.clone(); t.needsUpdate = true; t.repeat.set(rx, ry);
            return new T.MeshStandardMaterial({ map: t, transparent: true, alphaTest: 0.2, side: T.DoubleSide, roughness: 1, color: 0xffffff });
        };
        // back panel (sloped), roof, sides
        var back = new T.Mesh(new T.PlaneGeometry(hw * 2, Math.hypot(h, depth * 0.6)), netMat(hw * 2 / 0.12 / 4, Math.hypot(h, depth * 0.6) / 0.12 / 4));
        back.position.set(depth * 0.7, h / 2, 0);
        back.rotation.y = Math.PI / 2;
        back.rotation.x = 0;
        back.rotation.z = 0;
        back.rotateX(-Math.atan2(depth * 0.6, h));
        var roof = new T.Mesh(new T.PlaneGeometry(depth * 0.4, hw * 2), netMat(depth * 0.4 / 0.48, hw * 2 / 0.48));
        roof.rotation.x = -Math.PI / 2;
        roof.position.set(depth * 0.2, h, 0);
        g.add(back, roof);
        [-1, 1].forEach(function (s) {
            var shape = new T.Shape();
            shape.moveTo(0, 0); shape.lineTo(depth, 0); shape.lineTo(depth * 0.4, h); shape.lineTo(0, h); shape.lineTo(0, 0);
            var sideNet = new T.Mesh(new T.ShapeGeometry(shape), netMat(1 / 0.48, 1 / 0.48));
            sideNet.position.set(0, 0, s * hw);
            g.add(sideNet);
        });
        g.position.set(side * L / 2, 0, 0);
        if (side < 0) { g.rotation.y = Math.PI; }
        scene.add(g);
        return g;
    }

    // Ad boards along the touchlines and behind the goals.
    function adTexture(text, bg, fg) {
        var c = canvas(1024, 64), g = c.getContext('2d');
        g.fillStyle = bg; g.fillRect(0, 0, 1024, 64);
        g.fillStyle = fg; g.font = '900 40px system-ui, sans-serif'; g.textBaseline = 'middle';
        // repeat at the measured width plus a gap, so copies never run into each other
        var step = Math.ceil(g.measureText(text).width) + 56;
        for (var x = 24; x < 1024; x += step) { g.fillText(text, x, 34); }
        var t = new T.CanvasTexture(c); t.encoding = T.sRGBEncoding; t.anisotropy = 4;
        return t;
    }

    function makeBoards(scene) {
        var mats = [adTexture('GOLD MANAGER', '#101828', '#f5b301'), adTexture('GOLD MANAGER', '#f5b301', '#101828')]
            .map(function (t) { return new T.MeshStandardMaterial({ map: t, emissive: 0xffffff, emissiveMap: t, emissiveIntensity: 0.35, roughness: 0.6 }); });
        var h = 0.9, k = 0;
        var add = function (len, x, z, ry) {
            var m = new T.Mesh(new T.BoxGeometry(len, h, 0.12), mats[k++ % 2]);
            m.position.set(x, h / 2, z); m.rotation.y = ry; m.castShadow = true; m.receiveShadow = true;
            scene.add(m);
        };
        for (var x = -45; x <= 45; x += 15) { add(14.6, x, -(W / 2 + 4), 0); add(14.6, x, W / 2 + 4, Math.PI); }
        [-1, 1].forEach(function (s) { add(18, s * (L / 2 + 4.5), -12, s * Math.PI / 2); add(18, s * (L / 2 + 4.5), 12, s * Math.PI / 2); });
    }

    // Stands: stepped concrete tiers with an instanced crowd, a roof and four light towers.
    function makeStadium(scene) {
        var concrete = new T.MeshStandardMaterial({ color: 0x5b6270, roughness: 0.95 });
        var seatMat = new T.MeshStandardMaterial({ color: 0x1d3f7a, roughness: 0.8 });
        var roofMat = new T.MeshStandardMaterial({ color: 0xd9dde3, roughness: 0.6, metalness: 0.3, side: T.DoubleSide });
        var rows = 22, rowH = 0.55, rowD = 0.85;
        var crowdPos = [];
        function stand(len, cx, cz, ry, gap, noRoof) {
            var g = new T.Group();
            for (var i = 0; i < rows; i++) {
                var step = new T.Mesh(new T.BoxGeometry(len, rowH, rowD), i % 6 === 5 ? concrete : seatMat);
                step.position.set(0, 0.8 + i * rowH, gap + i * rowD);
                step.receiveShadow = true;
                g.add(step);
                for (var x = -len / 2 + 0.5; x < len / 2 - 0.4; x += 0.62) {
                    if (Math.random() < 0.82) { crowdPos.push({ g: g, x: x + (Math.random() - 0.5) * 0.12, y: 0.8 + i * rowH + rowH / 2 + 0.36, z: gap + i * rowD - 0.08 }); }
                }
            }
            var back = new T.Mesh(new T.BoxGeometry(len, rows * rowH + 3, 0.6), concrete);
            back.position.set(0, (rows * rowH + 3) / 2, gap + rows * rowD + 0.3);
            g.add(back);
            var roof = new T.Mesh(new T.BoxGeometry(len + 2, 0.25, rows * rowD * 0.85), roofMat);
            roof.position.set(0, rows * rowH + 4.2, gap + rows * rowD * 0.55);
            roof.rotation.x = -0.08;
            roof.castShadow = true;
            g.add(roof);
            roof.visible = !noRoof;
            g.userData.roof = roof;
            g.position.set(cx, 0, cz);
            g.rotation.y = ry;
            scene.add(g);
            g.updateMatrixWorld(true);
            return g;
        }
        // long sides: the TV camera sits in one of them (the other when the ends are swapped),
        // and the roof over the lens is hidden while it is there (see sideRoofs below)
        var far = stand(120, 0, W / 2 + 7, 0, 0);
        var main = stand(120, 0, -(W / 2 + 7), Math.PI, 0, true);
        scene.userData.sideRoofs = [{ roof: main.userData.roof, side: -1 }, { roof: far.userData.roof, side: 1 }];
        // end stands: local +Z (rows climbing away) must point away from the pitch
        stand(80, L / 2 + 8, 0, Math.PI / 2, 0);
        stand(80, -(L / 2 + 8), 0, -Math.PI / 2, 0);
        // crowd: one instanced draw, randomised shirt colours, slight size variation
        // Crowd: torso + head, two instanced draws. Mostly dark everyday clothing with a share
        // of the two clubs' colours, as in a real stand; skin tones vary.
        var body = new T.BoxGeometry(0.44, 0.6, 0.3);
        body.translate(0, -0.06, 0);
        var headGeo = new T.SphereGeometry(0.12, 8, 6);
        var crowd = new T.InstancedMesh(body, new T.MeshLambertMaterial({ color: 0xffffff }), crowdPos.length);
        var heads = new T.InstancedMesh(headGeo, new T.MeshLambertMaterial({ color: 0xffffff }), crowdPos.length);
        var m4 = new T.Matrix4(), v = new T.Vector3(), q = new T.Quaternion(), s = new T.Vector3(), col = new T.Color();
        var clothes = [0x1f2937, 0x111827, 0x374151, 0x4b5563, 0x6b7280, 0xd1d5db, 0x1e3a5f, 0x3f2d20, 0x7f1d1d, 0x14532d];
        var club = [0x1f4fbf, 0xf5c518, 0xe9ecef, 0x9b1c1c];
        var skins = [0xf1c7a5, 0xe0ac83, 0xc68a5f, 0x9c6741, 0x6e4529];
        var up = new T.Vector3();
        crowdPos.forEach(function (p, i) {
            v.set(p.x, p.y, p.z).applyMatrix4(p.g.matrixWorld);
            q.setFromRotationMatrix(new T.Matrix4().extractRotation(p.g.matrixWorld));
            var sc = 0.88 + Math.random() * 0.22;
            s.set(sc, sc, sc);
            m4.compose(v, q, s);
            crowd.setMatrixAt(i, m4);
            col.setHex(Math.random() < 0.35 ? club[(Math.random() * club.length) | 0] : clothes[(Math.random() * clothes.length) | 0]).multiplyScalar(0.7 + Math.random() * 0.3);
            crowd.setColorAt(i, col);
            up.set(0, 0.36 * sc, 0);
            m4.compose(v.clone().add(up), q, s);
            heads.setMatrixAt(i, m4);
            col.setHex(skins[(Math.random() * skins.length) | 0]);
            heads.setColorAt(i, col);
        });
        [crowd, heads].forEach(function (im) {
            im.instanceMatrix.needsUpdate = true;
            if (im.instanceColor) { im.instanceColor.needsUpdate = true; }
            scene.add(im);
        });
        // light towers
        var steel = new T.MeshStandardMaterial({ color: 0x9aa3ad, roughness: 0.5, metalness: 0.6 });
        var lamp = new T.MeshStandardMaterial({ color: 0xffffff, emissive: 0xfff5d8, emissiveIntensity: 1.2 });
        [[1, 1], [1, -1], [-1, 1], [-1, -1]].forEach(function (c) {
            var mast = new T.Mesh(new T.CylinderGeometry(0.35, 0.6, 38, 8), steel);
            mast.position.set(c[0] * (L / 2 + 22), 19, c[1] * (W / 2 + 24));
            var head = new T.Mesh(new T.BoxGeometry(5, 3, 0.6), lamp);
            head.position.set(c[0] * (L / 2 + 21), 38.5, c[1] * (W / 2 + 23));
            head.lookAt(0, 0, 0);
            scene.add(mast, head);
        });
        return crowd;
    }

    function makeLights(scene, sunDir, small) {
        var hemi = new T.HemisphereLight(0xcfe3ff, 0x3a5a2a, 0.95);
        scene.add(hemi);
        var sun = new T.DirectionalLight(0xfff1dc, 2.1);
        sun.position.copy(sunDir).multiplyScalar(120);
        sun.castShadow = true;
        // a coarser map with a wide PCF kernel gives a soft penumbra instead of a cut-out silhouette
        sun.shadow.mapSize.set(2048, 2048);
        var sc = sun.shadow.camera;
        sc.left = -70; sc.right = 70; sc.top = 55; sc.bottom = -55; sc.near = 20; sc.far = 300;
        sun.shadow.bias = -0.0004;
        sun.shadow.normalBias = 0.02;
        sun.shadow.radius = small ? 1.8 : 2.4;
        scene.add(sun, sun.target);
        return { hemi: hemi, sun: sun };
    }

    // Ball: 0.22 m, classic panel texture, real shadow, spin from distance travelled.
    function ballTexture() {
        var c = canvas(512, 256), g = c.getContext('2d');
        g.fillStyle = '#f4f4f2'; g.fillRect(0, 0, 512, 256);
        g.fillStyle = '#1a1a1a';
        var pent = function (cx, cy, r) {
            g.beginPath();
            for (var i = 0; i < 5; i++) { var a = -Math.PI / 2 + i * Math.PI * 2 / 5; g.lineTo(cx + Math.cos(a) * r, cy + Math.sin(a) * r * 0.9); }
            g.closePath(); g.fill();
        };
        for (var row = 0; row < 3; row++) {
            for (var col = 0; col < 6; col++) {
                pent(col * 85 + (row % 2 ? 42 : 0) + 20, 40 + row * 88, 22);
            }
        }
        var t = new T.CanvasTexture(c); t.encoding = T.sRGBEncoding;
        return t;
    }

    function makeBall(scene) {
        var ball = new T.Mesh(new T.SphereGeometry(0.11, 32, 20), new T.MeshStandardMaterial({ map: ballTexture(), roughness: 0.45 }));
        ball.castShadow = true;
        ball.position.set(0, 0.11, 0);
        scene.add(ball);
        // contact shadow: a soft dark blob that keeps the ball readable from far away
        var bc = document.createElement('canvas');
        bc.width = bc.height = 64;
        var g = bc.getContext('2d'), grd = g.createRadialGradient(32, 32, 2, 32, 32, 32);
        grd.addColorStop(0, 'rgba(0,0,0,0.55)'); grd.addColorStop(1, 'rgba(0,0,0,0)');
        g.fillStyle = grd; g.fillRect(0, 0, 64, 64);
        var blob = new T.Mesh(new T.PlaneGeometry(0.6, 0.6), new T.MeshBasicMaterial({ map: new T.CanvasTexture(bc), transparent: true, depthWrite: false }));
        blob.rotation.x = -Math.PI / 2;
        blob.position.y = 0.012;
        blob.renderOrder = 1;
        scene.add(blob);
        ball.userData.blob = blob;
        return ball;
    }

    // No roof between the lens and the pitch: the long-side roof behind the camera is hidden.
    function updateRoofs(world) {
        var cz = world.camera.position.z;
        (world.scene.userData.sideRoofs || []).forEach(function (r) {
            r.roof.visible = !(cz * r.side > W / 2);
        });
    }

    // SIP-0316 point 4: how sky, light, haze and grass look for the fixture's stored weather.
    // Rendering only: the effect on play lives in the match engine (SIP-0315). Every preset keeps
    // the players and the ball readable: haze never closes in on the near half of the pitch.
    var WEATHER = {
        overcast: { top: 0x6f7a87, horizon: 0xc0c6cd, glow: 0, hemi: [0xd3d9df, 0.9], sun: [0xeeeeea, 0.45],
            shadow: 10, fog: [200, 650], exposure: 0.9, dull: true },
        windy: { top: 0x3a6fbe, horizon: 0xc8d8e8, glow: 0.6, hemi: [0xd6e6ff, 1.0], sun: [0xfff3e2, 1.85],
            shadow: 3, fog: [200, 720] },
        rain: { top: 0x434b55, horizon: 0x87909a, glow: 0, hemi: [0xb9c3cd, 0.95], sun: [0xdde5ee, 0.55],
            shadow: 9, fog: [90, 420], exposure: 0.95, wet: true, rain: true },
        fog: { top: 0xaab1b8, horizon: 0xaab1b8, glow: 0, hemi: [0xe2e6ea, 1.15], sun: [0xf0f0ee, 0.6],
            shadow: 9, fog: [14, 135], exposure: 1.0, dull: true },
        cold: { top: 0x5a84c2, horizon: 0xd5e1ee, glow: 0.8, hemi: [0xdbe8ff, 0.95], sun: [0xeaf2ff, 1.7],
            shadow: 3, fog: [240, 760], frost: true }
    };
    var RAIN_X = 75, RAIN_Z = 55, RAIN_TOP = 45, DROP = 0.9, SLANT = 0.12;

    function seedDrop(pos, i, y) {
        var x = (Math.random() * 2 - 1) * RAIN_X, z = (Math.random() * 2 - 1) * RAIN_Z, o = i * 6;
        pos[o] = x; pos[o + 1] = y; pos[o + 2] = z;
        pos[o + 3] = x + DROP * SLANT; pos[o + 4] = y - DROP; pos[o + 5] = z;
    }

    // Rain: thin slanted streaks over the pitch, one draw call, positions moved on the CPU.
    function makeRain(scene, count) {
        var pos = new Float32Array(count * 6), speed = new Float32Array(count);
        for (var i = 0; i < count; i++) {
            seedDrop(pos, i, DROP + Math.random() * (RAIN_TOP - DROP));
            speed[i] = 22 + Math.random() * 8;
        }
        var geo = new T.BufferGeometry();
        geo.setAttribute('position', new T.BufferAttribute(pos, 3));
        var lines = new T.LineSegments(geo, new T.LineBasicMaterial({
            color: 0xc4d0dc, transparent: true, opacity: 0.32, depthWrite: false
        }));
        lines.frustumCulled = false;
        scene.add(lines);
        return { lines: lines, pos: pos, speed: speed, count: count };
    }

    // Unknown or empty codes keep the default sunny scene. motion=false (reduced motion) skips the rain.
    function applyWeather(world, code, heated, motion) {
        var p = Object.prototype.hasOwnProperty.call(WEATHER, code) ? WEATHER[code] : null;
        world.weather = { code: p ? code : 'sunny', frost: false, rain: null };
        if (!p) { return world.weather; }
        var u = world.sky.material.uniforms;
        u.top.value.setHex(p.top);
        u.horizon.value.setHex(p.horizon);
        u.glow.value = p.glow;
        world.lights.hemi.color.setHex(p.hemi[0]);
        world.lights.hemi.intensity = p.hemi[1];
        world.lights.sun.color.setHex(p.sun[0]);
        world.lights.sun.intensity = p.sun[1];
        world.lights.sun.shadow.radius = p.shadow;
        // the sky ignores fog, so the haze takes the horizon colour and the two meet seamlessly
        world.scene.fog.color.setHex(p.horizon);
        world.scene.fog.near = p.fog[0];
        world.scene.fog.far = p.fog[1];
        if (p.exposure && world.renderer) { world.renderer.toneMappingExposure = p.exposure; }
        var grass = world.ground.material;
        var apron = world.ground.userData.apron ? world.ground.userData.apron.material : null;
        if (p.dull) {
            // flat light under cloud: the stripes lose their sunny saturation
            grass.color.setRGB(0.84, 0.87, 0.88);
        }
        if (p.wet) {
            grass.color.setScalar(0.78);
            grass.roughness = 0.55;
            if (apron) { apron.color.multiplyScalar(0.8); apron.roughness = 0.6; }
        }
        if (p.frost && !heated) {
            // a heated pitch stays green; otherwise a pale frost over the stripes
            grass.color.setRGB(1.05, 1.1, 1.18);
            grass.emissive.setHex(0xa9b8bd);
            grass.emissiveIntensity = 0.14;
            grass.roughness = 1;
            if (apron) { apron.color.lerp(new T.Color(0xc9d6d2), 0.35); }
            world.weather.frost = true;
        }
        if (p.rain && motion !== false) {
            world.weather.rain = makeRain(world.scene, world.small ? 1400 : 3000);
        }
        return world.weather;
    }

    function tickWeather(world, dt) {
        var r = world && world.weather && world.weather.rain;
        if (!r || !(dt > 0)) { return; }
        var p = r.pos;
        for (var i = 0; i < r.count; i++) {
            var o = i * 6, dy = r.speed[i] * dt;
            p[o + 1] -= dy; p[o + 4] -= dy;
            p[o] += dy * SLANT; p[o + 3] += dy * SLANT;
            if (p[o + 4] < 0) { seedDrop(p, i, RAIN_TOP); }
        }
        r.lines.geometry.attributes.position.needsUpdate = true;
    }

    // Frees GPU memory when the page hides the scene (pagehide, rebuild).
    function dispose(world) {
        if (!world) { return; }
        world.scene.traverse(function (o) {
            if (o.geometry) { o.geometry.dispose(); }
            var mats = o.material ? (Array.isArray(o.material) ? o.material : [o.material]) : [];
            mats.forEach(function (m) {
                Object.keys(m).forEach(function (k) { if (m[k] && m[k].isTexture) { m[k].dispose(); } });
                m.dispose();
            });
        });
        world.renderer.dispose();
        if (world.renderer.domElement.parentNode) { world.renderer.domElement.parentNode.removeChild(world.renderer.domElement); }
    }

    w.GMWorld = {
        L: L, W: W, isSmallScreen: isSmallScreen, dispose: dispose, updateRoofs: updateRoofs,
        applyWeather: applyWeather, tickWeather: tickWeather,
        create: function (container) {
            var small = isSmallScreen();
            var renderer = makeRenderer(container);
            var scene = new T.Scene();
            var sunDir = new T.Vector3(-0.45, 0.78, 0.42).normalize();
            scene.fog = new T.Fog(0xb7d0ea, 260, 800);
            var sky = makeSky(scene, sunDir);
            var ground = makePitch(scene, renderer);
            makeGoal(scene, 1);
            makeGoal(scene, -1);
            makeBoards(scene);
            makeStadium(scene);
            var lights = makeLights(scene, sunDir, small);
            var ball = makeBall(scene);
            var camera = new T.PerspectiveCamera(32, container.clientWidth / container.clientHeight, 0.3, 1500);
            return { renderer: renderer, scene: scene, camera: camera, ball: ball, lights: lights, small: small,
                sky: sky, ground: ground };
        }
    };
})(window);
