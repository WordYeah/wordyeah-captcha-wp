/* WordYeah Captcha bundled local fallback widget (GPLv2+, zero dependencies) */
(function (window, document) {
    'use strict';

    if (window.WordYeahCaptcha && window.WordYeahCaptcha.__loaded) {
        return;
    }

    function toHex(buffer) {
        var bytes = new Uint8Array(buffer);
        var out = '';
        for (var i = 0; i < bytes.length; i++) {
            out += bytes[i].toString(16).padStart(2, '0');
        }
        return out;
    }

    function sha256Hex(text) {
        var data = new TextEncoder().encode(text);
        return window.crypto.subtle.digest('SHA-256', data).then(toHex);
    }

    function solveChallenge(challenge) {
        var max = typeof challenge.maxnumber === 'number' ? challenge.maxnumber : 100000;
        var salt = String(challenge.salt || '');
        var target = String(challenge.challenge || '').toLowerCase();
        var started = Date.now();

        function step(n) {
            if (n > max) {
                return Promise.reject(new Error('Challenge solution not found'));
            }
            return sha256Hex(salt + String(n)).then(function (digest) {
                if (digest === target) {
                    return {
                        algorithm: challenge.algorithm || 'SHA-256',
                        challenge: challenge.challenge,
                        number: n,
                        salt: salt,
                        signature: challenge.signature || '',
                        took: Date.now() - started
                    };
                }
                if (n % 200 === 0) {
                    return new Promise(function (resolve) {
                        window.setTimeout(function () {
                            resolve(step(n + 1));
                        }, 0);
                    });
                }
                return step(n + 1);
            });
        }

        return step(0);
    }

    function injectBaseStyles() {
        if (document.getElementById('wy-widget-style')) {
            return;
        }
        var style = document.createElement('style');
        style.id = 'wy-widget-style';
        style.textContent =
            '.wy-box{display:flex;align-items:center;justify-content:space-between;gap:12px;' +
            'padding:10px 14px;border:1px solid #cbd5e1;border-radius:var(--wy-radius,8px);' +
            'background:#ffffff;color:#0f172a;font-size:14px;max-width:340px;margin:8px 0;box-sizing:border-box;}' +
            '.wy-box-main{display:flex;align-items:center;gap:10px;cursor:pointer;}' +
            '.wy-box-cb{width:18px;height:18px;accent-color:var(--wy-accent,#2563eb);cursor:pointer;}' +
            '.wy-box-brand{font-size:12px;color:#64748b;white-space:nowrap;}' +
            '.wy-box[data-state="verified"]{border-color:var(--wy-accent,#16a34a);}' +
            '.wy-box[data-state="error"]{border-color:#dc2626;}';
        document.head.appendChild(style);
    }

    function mountWidget(container) {
        if (!container || container.dataset.wyMounted === '1') {
            return;
        }
        container.dataset.wyMounted = '1';

        var issueUrl = container.getAttribute('data-challengeurl') || '/_challenge/issue';
        var sitekey = container.getAttribute('data-sitekey') || '';
        var brand = container.getAttribute('data-brand');
        var fieldName = container.getAttribute('data-field') || 'wordyeah_token';

        var box = document.createElement('div');
        box.className = 'wy-box';
        box.setAttribute('data-state', 'idle');

        var label = document.createElement('label');
        label.className = 'wy-box-main';

        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.className = 'wy-box-cb';

        var status = document.createElement('span');
        status.className = 'wy-box-status';
        status.textContent = '点击进行人机验证';

        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = fieldName;
        hidden.value = '';

        label.appendChild(cb);
        label.appendChild(status);
        box.appendChild(label);

        if (brand !== null && brand !== '') {
            var brandEl = document.createElement('span');
            brandEl.className = 'wy-box-brand';
            brandEl.textContent = brand;
            box.appendChild(brandEl);
        }

        container.innerHTML = '';
        container.appendChild(box);
        container.appendChild(hidden);

        cb.addEventListener('change', function () {
            if (!cb.checked || box.getAttribute('data-state') === 'verifying') {
                return;
            }
            box.setAttribute('data-state', 'verifying');
            cb.disabled = true;
            status.textContent = '正在验证...';

            var reqUrl = issueUrl;
            if (sitekey) {
                reqUrl += (reqUrl.indexOf('?') === -1 ? '?' : '&') + 'sitekey=' + encodeURIComponent(sitekey);
            }

            window.fetch(reqUrl, { credentials: 'same-origin' })
                .then(function (resp) {
                    if (!resp.ok) {
                        throw new Error('HTTP ' + resp.status);
                    }
                    return resp.json();
                })
                .then(solveChallenge)
                .then(function (solution) {
                    hidden.value = window.btoa(JSON.stringify(solution));
                    box.setAttribute('data-state', 'verified');
                    status.textContent = '已通过人机验证';
                })
                .catch(function () {
                    hidden.value = '';
                    cb.checked = false;
                    cb.disabled = false;
                    box.setAttribute('data-state', 'error');
                    status.textContent = '验证失败，请重试';
                });
        });
    }

    function mountAll(root) {
        injectBaseStyles();
        var scope = root || document;
        var nodes = scope.querySelectorAll('.wordyeah-widget');
        for (var i = 0; i < nodes.length; i++) {
            mountWidget(nodes[i]);
        }
    }

    window.WordYeahCaptcha = {
        __loaded: true,
        mountWidget: mountWidget,
        mountAll: mountAll
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            mountAll(document);
        });
    } else {
        mountAll(document);
    }
})(window, document);
