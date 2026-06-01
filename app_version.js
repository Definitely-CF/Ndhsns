/*
 * كاشف التحديثات التلقائي — يضمن ظهور أي تحديث جديد فوراً للمستخدم
 * دون الحاجة لمسح الكاش يدوياً. خفيف جداً ولا يستهلك موارد الهوست.
 */
(function () {
    'use strict';
    var KEY = 'app_build_version';
    var RELOAD_GUARD = 'app_build_reloaded_at';

    function clearCachesAndReload(newVersion) {
        // حماية من حلقة إعادة التحميل: لا نعيد التحميل أكثر من مرة كل 10 ثوانٍ
        var last = parseInt(sessionStorage.getItem(RELOAD_GUARD) || '0', 10);
        if (Date.now() - last < 10000) {
            try { localStorage.setItem(KEY, newVersion); } catch (e) {}
            return;
        }
        sessionStorage.setItem(RELOAD_GUARD, String(Date.now()));

        var done = function () {
            try { localStorage.setItem(KEY, newVersion); } catch (e) {}
            // إعادة تحميل مع تجاوز كاش المتصفح
            location.reload();
        };

        var tasks = [];
        // مسح Cache Storage (Service Worker caches)
        if (window.caches && caches.keys) {
            tasks.push(caches.keys().then(function (names) {
                return Promise.all(names.map(function (n) { return caches.delete(n); }));
            }).catch(function () {}));
        }
        // إلغاء تسجيل أي Service Worker قديم
        if (navigator.serviceWorker && navigator.serviceWorker.getRegistrations) {
            tasks.push(navigator.serviceWorker.getRegistrations().then(function (regs) {
                return Promise.all(regs.map(function (r) { return r.unregister(); }));
            }).catch(function () {}));
        }
        if (tasks.length) { Promise.all(tasks).then(done); } else { done(); }
    }

    function check() {
        // جلب بدون كاش لضمان معرفة آخر إصدار دائماً
        fetch('version.json?_=' + Date.now(), { cache: 'no-store', credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data || !data.version) return;
                var current;
                try { current = localStorage.getItem(KEY); } catch (e) { current = null; }
                if (!current) {
                    // أول زيارة: نحفظ الإصدار فقط بدون إعادة تحميل
                    try { localStorage.setItem(KEY, data.version); } catch (e) {}
                    return;
                }
                if (current !== data.version) {
                    clearCachesAndReload(data.version);
                }
            })
            .catch(function () {});
    }

    // فحص عند التحميل وعند عودة التبويب للواجهة
    check();
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) check();
    });
})();
