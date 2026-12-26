(function () {
    'use strict';

    var cfg = window.wordyeahCaptchaAdmin || {};
    var i18n = cfg.i18n || {};

    function msg(key, fallback) {
        return typeof i18n[key] === 'string' && i18n[key] !== '' ? i18n[key] : fallback;
    }

    function initModeToggle() {
        var inputs = document.querySelectorAll('input[name="wordyeah_captcha_settings[mode]"]');
        if (!inputs.length) {
            return;
        }
        var wySec = document.getElementById('wy-section-wordyeah');
        var tsSec = document.getElementById('wy-section-turnstile');
        var toWrap = document.getElementById('wy-dual-timeout-wrap');

        function syncMode(val) {
            if (wySec) {
                wySec.hidden = val === 'turnstile';
            }
            if (tsSec) {
                tsSec.hidden = val === 'wordyeah';
            }
            if (toWrap) {
                toWrap.hidden = val !== 'dual';
            }
            document.querySelectorAll('[data-mode-option]').forEach(function (el) {
                el.classList.toggle('is-active', el.getAttribute('data-mode-option') === val);
            });
        }

        inputs.forEach(function (inp) {
            inp.addEventListener('change', function () {
                if (inp.checked) {
                    syncMode(inp.value);
                }
            });
        });
    }

    function bindSubpanelToggle(inputId, panelId) {
        var inp = document.getElementById(inputId);
        var panel = document.getElementById(panelId);
        if (!inp || !panel) {
            return;
        }
        inp.addEventListener('change', function () {
            panel.hidden = !inp.checked;
        });
    }

    function initDirtyGuard() {
        var form = document.querySelector('form[data-wy-settings-form="1"]');
        if (!form) {
            return;
        }
        var dirty = false;
        var pendingHref = '';
        var bar = document.getElementById('wy-dirty-bar');
        var leaveBtn = document.getElementById('wy-dirty-leave');
        var stayBtn = document.getElementById('wy-dirty-stay');

        function markDirty() {
            dirty = true;
        }

        form.addEventListener('input', markDirty);
        form.addEventListener('change', markDirty);
        form.addEventListener('submit', function () {
            dirty = false;
        });

        window.addEventListener('beforeunload', function (e) {
            if (!dirty) {
                return;
            }
            e.preventDefault();
            e.returnValue = msg('unsavedLeave', '');
        });

        document.querySelectorAll('.wy-tabs .wy-tab').forEach(function (link) {
            link.addEventListener('click', function (e) {
                if (!dirty || link.classList.contains('is-active')) {
                    return;
                }
                if (bar) {
                    e.preventDefault();
                    pendingHref = link.href;
                    bar.hidden = false;
                    if (stayBtn) {
                        stayBtn.focus();
                    }
                }
            });
        });

        if (leaveBtn) {
            leaveBtn.addEventListener('click', function () {
                dirty = false;
                if (pendingHref) {
                    window.location.href = pendingHref;
                }
            });
        }

        if (stayBtn && bar) {
            stayBtn.addEventListener('click', function () {
                pendingHref = '';
                bar.hidden = true;
            });
        }
    }

    function initHealthCheck() {
        var btn = document.getElementById('wy-run-check');
        var out = document.getElementById('wy-check-output');
        if (!btn || !out || !cfg.ajaxUrl) {
            return;
        }

        btn.addEventListener('click', function () {
            btn.disabled = true;
            out.textContent = msg('checking', '正在检测接口连通性…');

            var fd = new FormData();
            fd.append('action', cfg.testAction || 'wordyeah_captcha_test_connection');
            fd.append('nonce', cfg.nonce || '');

            fetch(cfg.ajaxUrl, {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            })
                .then(function (r) {
                    return r.json();
                })
                .then(function (d) {
                    btn.disabled = false;
                    if (!d || !d.success) {
                        out.textContent = (d && d.data && d.data.message) ? String(d.data.message) : msg('checkFailed', '检测失败，请稍后重试。');
                        return;
                    }
                    out.textContent = '';
                    var frag = document.createDocumentFragment();
                    var checks = (d.data && Array.isArray(d.data.checks)) ? d.data.checks : [];
                    checks.forEach(function (c) {
                        var row = document.createElement('div');
                        row.className = 'wy-check-row ' + (c && c.ok ? 'is-ok' : 'is-err');

                        var nameEl = document.createElement('span');
                        nameEl.className = 'wy-check-name';
                        nameEl.textContent = c && c.name != null ? String(c.name) : '';

                        var msgEl = document.createElement('span');
                        msgEl.textContent = c && c.message != null ? String(c.message) : '';

                        row.appendChild(nameEl);
                        row.appendChild(msgEl);
                        frag.appendChild(row);
                    });
                    out.appendChild(frag);
                })
                .catch(function () {
                    btn.disabled = false;
                    out.textContent = msg('requestError', '网络请求异常，请检查后台连接后重试。');
                });
        });
    }

    function initResetStats() {
        var trigger = document.getElementById('wy-reset-stats');
        var bar = document.getElementById('wy-reset-confirm');
        var yesBtn = document.getElementById('wy-reset-confirm-yes');
        var cancelBtn = document.getElementById('wy-reset-confirm-cancel');
        var statusEl = document.getElementById('wy-reset-status');
        if (!trigger || !bar || !yesBtn || !cancelBtn) {
            return;
        }

        function setStatus(text, isError) {
            if (!statusEl) {
                return;
            }
            statusEl.textContent = text;
            statusEl.classList.toggle('is-err', Boolean(isError));
        }

        trigger.addEventListener('click', function () {
            setStatus('', false);
            bar.hidden = false;
            cancelBtn.focus();
        });

        cancelBtn.addEventListener('click', function () {
            bar.hidden = true;
            setStatus('', false);
            trigger.focus();
        });

        yesBtn.addEventListener('click', function () {
            if (!cfg.ajaxUrl) {
                setStatus(msg('resetFailed', '清空失败，请刷新页面后重试。'), true);
                return;
            }
            trigger.disabled = true;
            yesBtn.disabled = true;
            cancelBtn.disabled = true;
            setStatus(msg('resetting', '正在清空统计…'), false);

            var fd = new FormData();
            fd.append('action', cfg.resetAction || 'wordyeah_captcha_reset_stats');
            fd.append('nonce', cfg.nonce || '');

            fetch(cfg.ajaxUrl, {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            })
                .then(function (r) {
                    if (!r.ok) {
                        throw new Error('HTTP ' + r.status);
                    }
                    return r.json();
                })
                .then(function (d) {
                    if (!d || !d.success) {
                        throw new Error((d && d.data && d.data.message) ? String(d.data.message) : msg('resetFailed', '清空失败，请刷新页面后重试。'));
                    }
                    window.location.reload();
                })
                .catch(function (err) {
                    trigger.disabled = false;
                    yesBtn.disabled = false;
                    cancelBtn.disabled = false;
                    setStatus(err && err.message ? String(err.message) : msg('resetFailed', '清空失败，请刷新页面后重试。'), true);
                });
        });
    }

    function boot() {
        initModeToggle();
        bindSubpanelToggle('wy-sw-enable_comments', 'wy-comments-subpanel');
        bindSubpanelToggle('wy-sw-enable_l1_timing', 'wy-timing-ms-wrap');
        bindSubpanelToggle('wy-sw-antispam_enabled', 'wy-antispam-subpanel');
        initDirtyGuard();
        initHealthCheck();
        initResetStats();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
