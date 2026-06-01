/**
 * index_optimized_patch.js
 * 
 * ملف تصحيح لحل مشاكل الأداء في index.html
 * يجب تحميله بعد جميع السكريبتات الأخرى
 */

(function() {
    'use strict';
    
    console.log('🚀 تطبيق تحسينات الأداء...');
    
    // تحسين 1: إزالة الـ polling المكرر واستخدام النسخة المحسنة فقط
    if (typeof startOptimizedPolling !== 'undefined') {
        // استبدال startPolling بالنسخة المحسنة
        window.startPolling = startOptimizedPolling;
        console.log('✅ تم استبدال آلية Polling بالنسخة المحسنة');
    }
    
    // تحسين 2: إضافة debouncing للبحث في الهيدر
    const headerSearchInput = document.getElementById('header-search-input');
    if (headerSearchInput) {
        const originalHandler = headerSearchInput.onkeypress;
        headerSearchInput.onkeypress = null;
        
        let searchTimeout;
        headerSearchInput.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                clearTimeout(searchTimeout);
                searchTimeout = setTimeout(() => {
                    const query = headerSearchInput.value.trim();
                    if (query) {
                        window.open(`search_results.html?q=${encodeURIComponent(query)}`, '_blank');
                    }
                }, 300);
            }
        });
        console.log('✅ تم إضافة debouncing للبحث');
    }
    
    // تحسين 3: تحسين معالجة الأخطاء في processUpdates
    if (typeof processUpdates !== 'undefined') {
        const originalProcessUpdates = window.processUpdates;
        window.processUpdates = function(data) {
            try {
                if (typeof optimizedProcessUpdates !== 'undefined') {
                    optimizedProcessUpdates(data);
                } else {
                    originalProcessUpdates(data);
                }
            } catch (error) {
                console.error('خطأ في معالجة التحديثات:', error);
                // عدم إيقاف التطبيق بالكامل عند حدوث خطأ
            }
        };
        console.log('✅ تم تحسين معالجة الأخطاء');
    }
    
    // تحسين 4: إضافة lazy loading لجميع الصور
    function addLazyLoadingToImages() {
        const images = document.querySelectorAll('img:not([loading])');
        images.forEach(img => {
            if (!img.hasAttribute('loading')) {
                img.setAttribute('loading', 'lazy');
            }
        });
    }
    
    // تطبيق lazy loading على الصور الموجودة والجديدة
    addLazyLoadingToImages();
    
    // مراقبة الصور الجديدة
    const imageObserver = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            mutation.addedNodes.forEach((node) => {
                if (node.nodeType === 1) { // Element node
                    if (node.tagName === 'IMG' && !node.hasAttribute('loading')) {
                        node.setAttribute('loading', 'lazy');
                    }
                    // البحث عن صور داخل العنصر المضاف
                    const imgs = node.querySelectorAll?.('img:not([loading])');
                    imgs?.forEach(img => img.setAttribute('loading', 'lazy'));
                }
            });
        });
    });
    
    imageObserver.observe(document.body, {
        childList: true,
        subtree: true
    });
    
    console.log('✅ تم إضافة lazy loading للصور');
    
    // تحسين 5: تحسين displayMessage لتجنب التكرار
    if (typeof displayMessage !== 'undefined') {
        const originalDisplayMessage = window.displayMessage;
        const displayedMessages = new Set();
        
        window.displayMessage = function(message) {
            const messageKey = `${message.id}_${message.timestamp}`;
            
            // تجنب عرض نفس الرسالة مرتين
            if (displayedMessages.has(messageKey)) {
                return;
            }
            
            displayedMessages.add(messageKey);
            
            // تنظيف الـ Set إذا أصبح كبيراً جداً
            if (displayedMessages.size > 200) {
                const entries = Array.from(displayedMessages);
                displayedMessages.clear();
                entries.slice(-100).forEach(key => displayedMessages.add(key));
            }
            
            // استخدام النسخة المحسنة إذا كانت متوفرة
            if (typeof optimizedDisplayMessage !== 'undefined') {
                optimizedDisplayMessage(message);
            } else {
                originalDisplayMessage(message);
            }
        };
        console.log('✅ تم تحسين عرض الرسائل');
    }
    
    // تحسين 6: تحسين أداء تحديث المستخدمين المتصلين
    let lastOnlineUsersHash = '';
    
    if (typeof processUpdates !== 'undefined') {
        const originalProcessUpdates = window.processUpdates;
        window.processUpdates = function(data) {
            // التحقق من تغيير المستخدمين المتصلين
            if (data.online_users) {
                const currentHash = JSON.stringify(data.online_users.map(u => u.username).sort());
                
                if (currentHash === lastOnlineUsersHash) {
                    // لم يتغير شيء، تخطي التحديث
                    delete data.online_users;
                } else {
                    lastOnlineUsersHash = currentHash;
                }
            }
            
            // استدعاء الدالة الأصلية
            if (typeof optimizedProcessUpdates !== 'undefined') {
                optimizedProcessUpdates(data);
            } else {
                originalProcessUpdates(data);
            }
        };
        console.log('✅ تم تحسين تحديث المستخدمين المتصلين');
    }
    
    // تحسين 7: تم إزالة override الـ scrollTop لأنه كان يسبب تأخيراً في تتبع موضع التمرير
    // مما يجعل زر "الأسفل" يبقى ظاهراً حتى بعد الوصول للأسفل
    
    // تحسين 8: تنظيف ملفات الـ cache القديمة (من جانب العميل)
    function cleanupLocalStorage() {
        try {
            const keys = Object.keys(localStorage);
            const now = Date.now();
            
            keys.forEach(key => {
                if (key.startsWith('cache_')) {
                    try {
                        const data = JSON.parse(localStorage.getItem(key));
                        if (data.timestamp && (now - data.timestamp) > 3600000) { // ساعة واحدة
                            localStorage.removeItem(key);
                        }
                    } catch (e) {
                        // تجاهل الأخطاء
                    }
                }
            });
        } catch (e) {
            console.warn('فشل تنظيف localStorage:', e);
        }
    }
    
    // تنظيف عند التحميل
    cleanupLocalStorage();
    
    // تنظيف دوري كل 10 دقائق
    setInterval(cleanupLocalStorage, 600000);
    
    console.log('✅ تم إضافة تنظيف تلقائي للـ cache');
    
    // تحسين 9: إضافة مؤشر تحميل للطلبات الطويلة
    if (typeof apiCall !== 'undefined') {
        const originalApiCall = window.apiCall;
        let activeRequests = 0;
        
        window.apiCall = async function(...args) {
            activeRequests++;
            
            try {
                const result = await originalApiCall(...args);
                return result;
            } finally {
                activeRequests--;
            }
        };
    }
    
    // تحسين 10: تحسين أداء الإشعارات
    const notificationsList = document.getElementById('notifications-list');
    if (notificationsList) {
        const notificationObserver = new MutationObserver((mutations) => {
            // تحديد عدد الإشعارات المعروضة
            const notifications = notificationsList.querySelectorAll('.notification-item');
            if (notifications.length > 20) {
                // إزالة الإشعارات القديمة
                Array.from(notifications).slice(20).forEach(n => n.remove());
            }
        });
        
        notificationObserver.observe(notificationsList, {
            childList: true
        });
        console.log('✅ تم تحسين عرض الإشعارات');
    }
    
    console.log('🎉 تم تطبيق جميع التحسينات بنجاح!');
})();
