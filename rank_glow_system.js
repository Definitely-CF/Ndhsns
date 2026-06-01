/**
 * نظام التوهج الموحد للرتب - Havana Roleplay
 * يوفر ألوان توهج ثابتة لجميع الرتب في كل أقسام الموقع
 */

// تعريف ألوان التوهج لكل رتبة
const RANK_GLOW_COLORS = {
    4: { // مالك السيرفر
        name: 'مالك السيرفر',
        icon: 'fa-crown',
        nameColor: '#FFD700',
        glowColor: 'rgba(255, 215, 0, 0.8)',
        badgeStyle: 'color: #000; background-image: linear-gradient(135deg, #FFD700, #FFA500); border-color: #FFD700;',
        textGlow: '0 0 15px rgba(255, 215, 0, 0.9), 0 0 30px rgba(255, 215, 0, 0.6)'
    },
    7: { // مبرمج السيرفر
        name: 'مبرمج السيرفر',
        icon: 'fa-code',
        nameColor: '#00C9FF',
        glowColor: 'rgba(0, 201, 255, 0.8)',
        badgeStyle: 'color: #fff; background-image: linear-gradient(135deg, #00C9FF, #92FE9D); border-color: #00C9FF;',
        textGlow: '0 0 12px rgba(0, 201, 255, 0.8), 0 0 25px rgba(0, 201, 255, 0.5)'
    },
    14: { // طاقم الإدارة العلوي
        name: 'طاقم الإدارة العلوي',
        icon: 'fa-user-tie',
        nameColor: '#ff4d4d',
        glowColor: 'rgba(255, 77, 77, 0.8)',
        badgeStyle: 'color: #fff; background: #c80000; border-color: #ff4d4d;',
        textGlow: '0 0 10px rgba(255, 77, 77, 0.8), 0 0 20px rgba(255, 77, 77, 0.5)'
    },
    13: { // مسؤول الإدارة العامة
        name: 'مسؤول الإدارة العامة',
        icon: 'fa-user-shield',
        nameColor: '#d13c3c',
        glowColor: 'rgba(209, 60, 60, 0.7)',
        badgeStyle: 'color: #fff; background: #a11515; border-color: #d13c3c;',
        textGlow: '0 0 8px rgba(209, 60, 60, 0.7), 0 0 16px rgba(209, 60, 60, 0.4)'
    },
    12: { // مساعد الإدارة العامة
        name: 'مساعد الإدارة العامة',
        icon: 'fa-user-cog',
        nameColor: '#a84848',
        glowColor: 'rgba(168, 72, 72, 0.6)',
        badgeStyle: 'color: #fff; background: #7a1c1c; border-color: #a84848;',
        textGlow: '0 0 6px rgba(168, 72, 72, 0.6)'
    },
    15: { // مسؤول العصابات
        name: 'مسؤول العصابات',
        icon: 'fa-skull-crossbones',
        nameColor: '#9e9e9e',
        glowColor: 'rgba(255, 255, 255, 0.4)',
        badgeStyle: 'color: #fff; background: #434343; border-color: #6e6e6e;',
        textGlow: '0 0 8px rgba(255, 255, 255, 0.4)'
    },
    16: { // مسؤول المنظمات
        name: 'مسؤول المنظمات',
        icon: 'fa-building-user',
        nameColor: '#0077cc',
        glowColor: 'rgba(0, 119, 204, 0.6)',
        badgeStyle: 'color: #fff; background: #00529b; border-color: #0077cc;',
        textGlow: '0 0 8px rgba(0, 119, 204, 0.6)'
    },
    6: { // قائد الـ FBI
        name: 'قائد الـ FBI',
        icon: 'fa-user-secret',
        nameColor: '#e57373',
        glowColor: 'rgba(229, 115, 115, 0.6)',
        badgeStyle: 'color: #fff; background-color: #b71c1c; border-color: #e57373;',
        textGlow: '0 0 8px rgba(229, 115, 115, 0.6)'
    },
    5: { // قائد شرطة لوس سانتوس
        name: 'قائد شرطة لوس سانتوس',
        icon: 'fa-shield-alt',
        nameColor: '#64b5f6',
        glowColor: 'rgba(100, 181, 246, 0.6)',
        badgeStyle: 'color: #fff; background-color: #1565c0; border-color: #64b5f6;',
        textGlow: '0 0 8px rgba(100, 181, 246, 0.6)'
    },
    17: { // قائد عصابة Vagos — توهج أصفر متوهج
        name: 'قائد عصابة Vagos',
        icon: 'fa-skull-crossbones',
        nameColor: '#FFD600',
        glowColor: 'rgba(255, 214, 0, 0.85)',
        badgeStyle: 'color: #1a1100; background-image: linear-gradient(135deg, #FFD600, #FFAB00); border-color: #FFD600;',
        textGlow: '0 0 12px rgba(255, 214, 0, 0.95), 0 0 24px rgba(255, 171, 0, 0.55)'
    },
    18: { // قائد عصابة Ballas — توهج زهري
        name: 'قائد عصابة Ballas',
        icon: 'fa-skull-crossbones',
        nameColor: '#FF59B6',
        glowColor: 'rgba(255, 89, 182, 0.85)',
        badgeStyle: 'color: #fff; background-image: linear-gradient(135deg, #E91E63, #AD1457); border-color: #FF59B6;',
        textGlow: '0 0 12px rgba(255, 89, 182, 0.95), 0 0 24px rgba(173, 20, 87, 0.55)'
    },
    19: { // قائد عصابة Rifa — توهج أزرق متوهج
        name: 'قائد عصابة Rifa',
        icon: 'fa-skull-crossbones',
        nameColor: '#42A5F5',
        glowColor: 'rgba(66, 165, 245, 0.85)',
        badgeStyle: 'color: #fff; background-image: linear-gradient(135deg, #1E88E5, #0D47A1); border-color: #42A5F5;',
        textGlow: '0 0 12px rgba(66, 165, 245, 0.95), 0 0 24px rgba(13, 71, 161, 0.55)'
    },
    20: { // قائد عصابة Grove Street — توهج أخضر متوهج
        name: 'قائد عصابة Grove Street',
        icon: 'fa-tree',
        nameColor: '#00E676',
        glowColor: 'rgba(0, 230, 118, 0.85)',
        badgeStyle: 'color: #052b09; background-image: linear-gradient(135deg, #00E676, #00C853); border-color: #00E676;',
        textGlow: '0 0 12px rgba(0, 230, 118, 0.95), 0 0 24px rgba(0, 200, 83, 0.55)'
    },
    21: { // قائد عصابة Varrios Los Aztecas — توهج أزرق ساطع
        name: 'قائد عصابة Varrios Los Aztecas',
        icon: 'fa-feather',
        nameColor: '#00BFFF',
        glowColor: 'rgba(0, 191, 255, 0.95)',
        badgeStyle: 'color: #fff; background-image: linear-gradient(135deg, #00BFFF, #0091EA); border-color: #00BFFF;',
        textGlow: '0 0 14px rgba(0, 191, 255, 1), 0 0 28px rgba(0, 145, 234, 0.6)'
    },
    8: { // إدارة المنتدى
        name: 'إدارة المنتدى',
        icon: 'fa-shield-alt',
        nameColor: '#f9d423',
        glowColor: 'rgba(248, 54, 0, 0.7)',
        badgeStyle: 'color: #fff; background-image: linear-gradient(135deg, #f83600, #f9d423); border-color: #f83600;',
        textGlow: '0 0 10px rgba(248, 54, 0, 0.7), 0 0 20px rgba(249, 212, 35, 0.5)'
    },
    10: { // فريق الإدارة الرسمي
        name: 'فريق الإدارة الرسمي',
        icon: 'fa-sitemap',
        nameColor: '#8a6a29',
        glowColor: 'rgba(138, 106, 41, 0.5)',
        badgeStyle: 'color: #e0e0e0; background: #3d2d0c; border-color: #8a6a29;',
        textGlow: '0 0 6px rgba(138, 106, 41, 0.5)'
    },
    11: { // أدمن السيرفر
        name: 'أدمن السيرفر',
        icon: 'fa-shield-halved',
        nameColor: '#8a6a29',
        glowColor: 'rgba(138, 106, 41, 0.5)',
        badgeStyle: 'color: #e0e0e0; background: #3d2d0c; border-color: #8a6a29;',
        textGlow: '0 0 6px rgba(138, 106, 41, 0.5)'
    },
    9: { // فريق الدعم الفني
        name: 'فريق الدعم الفني',
        icon: 'fa-headset',
        nameColor: '#4fb3bf',
        glowColor: 'rgba(79, 179, 191, 0.6)',
        badgeStyle: 'color: #fff; background: #00838f; border-color: #4fb3bf;',
        textGlow: '0 0 8px rgba(79, 179, 191, 0.6)'
    },
    0: { // عضو عادي
        name: 'عضو',
        icon: 'fa-user',
        nameColor: '#a0a0a0',
        glowColor: 'transparent',
        badgeStyle: 'color: #a0a0a0; background: rgba(138, 138, 138, 0.1); border-color: #555;',
        textGlow: 'none'
    },
    22: { // VIP — رتبة تكريمية بصلاحيات عضو، باسم متوهج وشرارات نار
        name: 'VIP',
        icon: 'fa-crown',
        nameColor: '#FFC107',
        glowColor: 'rgba(255, 152, 0, 0.85)',
        badgeStyle: 'color: #2a0e00; background-image: linear-gradient(135deg, #FFEB3B 0%, #FFC107 25%, #FF8F00 70%, #D84315 100%); border-color: #FFB74D;',
        textGlow: '0 0 10px rgba(255, 152, 0, 0.95), 0 0 22px rgba(244, 67, 54, 0.55), 0 0 38px rgba(244, 67, 54, 0.3)',
        nameClass: 'vip-flame-name',
        badgeClass: 'user-rank-badge-vip-flame'
    }
};

// رتب تنتمي لتأثيرات خاصة (شرارات/أنيميشن DOM إضافي)
const SPECIAL_NAME_RANKS = new Set([22]);

/**
 * الحصول على معلومات الرتبة
 * @param {number|string} rank - رقم الرتبة
 * @returns {object} معلومات الرتبة
 */
function getRankGlowInfo(rank) {
    const rankId = parseInt(rank, 10);
    return RANK_GLOW_COLORS[rankId] || RANK_GLOW_COLORS[0];
}

/**
 * إنشاء شارة الرتبة مع التوهج
 * @param {number|string} rank - رقم الرتبة
 * @param {boolean} isSmall - حجم صغير
 * @returns {HTMLElement} عنصر الشارة
 */
function createGlowingRankBadge(rank, isSmall = false) {
    const rankInfo = getRankGlowInfo(rank);
    const badge = document.createElement('span');
    badge.className = 'user-rank-badge' + (rankInfo.badgeClass ? ' ' + rankInfo.badgeClass : '');
    badge.style.cssText = rankInfo.badgeStyle;
    badge.innerHTML = `<i class="fas ${rankInfo.icon}"></i> ${rankInfo.name}`;
    if (isSmall) {
        badge.style.fontSize = '0.75em';
        badge.style.padding = '2px 6px';
    }
    return badge;
}

/**
 * إرجاع class اسم خاص للرتبة (مثلاً VIP) — أو سلسلة فارغة لباقي الرتب
 */
function getRankNameClass(rank) {
    const info = getRankGlowInfo(rank);
    return info.nameClass || '';
}

/**
 * هل هذه الرتبة تستحق تأثير الشرارات/الأنيميشن الخاص؟
 */
function isSpecialRank(rank) {
    return SPECIAL_NAME_RANKS.has(parseInt(rank, 10));
}

/**
 * زخرفة عنصر اسم بشرارات VIP (إن لم تكن مضافة من قبل)
 * يعمل بأمان: لا يضاعف الشرارات إن تمت الزخرفة مسبقاً.
 */
function decorateVipName(el) {
    if (!el || el.dataset.vipDecorated === '1') return;
    el.classList.add('vip-flame-name');
    el.dataset.vipDecorated = '1';

    const sparks = document.createElement('span');
    sparks.className = 'vip-flame-sparks';
    sparks.setAttribute('aria-hidden', 'true');

    // 6 شرارات بمواضع/تأخيرات/ألوان متنوعة لتعطي ظهور حركة فعلية
    const positions = [
        { left: '8%',  delay: '0s',    color: '#FFD54F' },
        { left: '22%', delay: '0.45s', color: '#FFA000' },
        { left: '40%', delay: '0.9s',  color: '#FF6F00' },
        { left: '58%', delay: '1.35s', color: '#FFE082' },
        { left: '76%', delay: '1.8s',  color: '#FF8A65' },
        { left: '92%', delay: '2.2s',  color: '#FFB300' },
    ];
    positions.forEach(p => {
        const s = document.createElement('span');
        s.className = 'vip-spark';
        s.style.left = p.left;
        s.style.animationDelay = p.delay;
        s.style.background = p.color;
        s.style.color = p.color;
        sparks.appendChild(s);
    });

    el.appendChild(sparks);
}

/**
 * مسح كل أسماء الرتبة الخاصة وزخرفتها (يستدعى بعد التركيب الأول وعند التغيير)
 */
function scanAndDecorateSpecialNames(root) {
    const scope = root || document;
    if (!scope.querySelectorAll) return;
    scope.querySelectorAll('[data-rank="22"]').forEach(decorateVipName);
}

/**
 * بدء مراقب DOM لتطبيق تأثير VIP على الأسماء المضافة لاحقاً
 */
function initVipNameObserver() {
    if (typeof window === 'undefined' || !document.body) return;
    if (window.__vipObserverActive) return;
    window.__vipObserverActive = true;

    scanAndDecorateSpecialNames(document);

    const obs = new MutationObserver(mutations => {
        for (const m of mutations) {
            m.addedNodes.forEach(n => {
                if (!(n instanceof Element)) return;
                if (n.matches && n.matches('[data-rank="22"]')) decorateVipName(n);
                scanAndDecorateSpecialNames(n);
            });
        }
    });
    obs.observe(document.body, { childList: true, subtree: true });
}

if (typeof window !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initVipNameObserver, { once: true });
    } else {
        initVipNameObserver();
    }
}

/**
 * تطبيق توهج الاسم على عنصر
 * @param {HTMLElement} element - العنصر المستهدف
 * @param {number|string} rank - رقم الرتبة
 */
function applyNameGlow(element, rank) {
    const rankInfo = getRankGlowInfo(rank);
    element.style.color = rankInfo.nameColor;
    element.style.textShadow = rankInfo.textGlow;
}

/**
 * إنشاء اسم مستخدم مع توهج
 * @param {string} username - اسم المستخدم
 * @param {number|string} rank - رقم الرتبة
 * @param {string} tagName - نوع العنصر (span, a, etc.)
 * @returns {HTMLElement} عنصر الاسم
 */
function createGlowingUsername(username, rank, tagName = 'span') {
    const rankInfo = getRankGlowInfo(rank);
    const element = document.createElement(tagName);
    element.className = 'glowing-username';
    element.textContent = username;
    element.style.color = rankInfo.nameColor;
    element.style.textShadow = rankInfo.textGlow;
    element.style.fontWeight = '600';
    return element;
}

/**
 * الحصول على CSS للتوهج
 * @param {number|string} rank - رقم الرتبة
 * @returns {string} CSS string
 */
function getGlowCSS(rank) {
    const rankInfo = getRankGlowInfo(rank);
    return `color: ${rankInfo.nameColor}; text-shadow: ${rankInfo.textGlow}; font-weight: 600;`;
}

// تصدير للاستخدام العام
if (typeof window !== 'undefined') {
    window.RANK_GLOW_COLORS = RANK_GLOW_COLORS;
    window.getRankGlowInfo = getRankGlowInfo;
    window.createGlowingRankBadge = createGlowingRankBadge;
    window.applyNameGlow = applyNameGlow;
    window.createGlowingUsername = createGlowingUsername;
    window.getGlowCSS = getGlowCSS;
    window.getRankNameClass = getRankNameClass;
    window.isSpecialRank = isSpecialRank;
    window.decorateVipName = decorateVipName;
    window.scanAndDecorateSpecialNames = scanAndDecorateSpecialNames;
}
