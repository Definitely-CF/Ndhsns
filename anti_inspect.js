/*
 * anti_inspect.js — رادع فحص بسيط (Deterrent فقط).
 *
 * ملاحظة صريحة: لا يمكن لأي موقع منع مستخدم متمكّن نهائياً من رؤية ملفات
 * الواجهة، فالمتصفح يحتاجها ليعمل. هذا السكربت يجعل النسخ/الفحص أصعب
 * وغير مريح للعابثين فقط. الحماية الحقيقية مفروضة في الخادم (security.php).
 *
 * خفيف جداً: لا يستخدم حلقات debugger أو فحصاً دورياً (حتى لا يسبب أي لاق).
 */
(function () {
    'use strict';

    // تعطيل اختصارات أدوات المطوّر وعرض المصدر وحفظ الصفحة
    document.addEventListener('keydown', function (e) {
        var k = (e.key || '').toLowerCase();
        var block =
            e.key === 'F12' ||
            (e.ctrlKey && e.shiftKey && (k === 'i' || k === 'j' || k === 'c')) ||
            (e.ctrlKey && (k === 'u' || k === 's'));
        if (block) {
            e.preventDefault();
            e.stopPropagation();
            return false;
        }
    }, true);

    // منع قائمة المتصفح الافتراضية (النقر اليمين) كردع لحفظ الصور/المصدر.
    // لا نوقف الانتشار حتى تظل قوائم التطبيق الخاصة تعمل بشكل طبيعي.
    document.addEventListener('contextmenu', function (e) {
        e.preventDefault();
    }, false);

    // ردع سحب الصور خارج الصفحة
    document.addEventListener('dragstart', function (e) {
        if (e.target && e.target.tagName === 'IMG') e.preventDefault();
    }, false);
})();
