// نظام ردود الفعل المحسن (Enhanced Reaction System)
// يدعم الضغط المطول لعرض خيارات الإيموجيات والنقر السريع للإعجاب

class ReactionSystem {
    constructor() {
        this.reactions = {
            'heart': { emoji: '❤️', name: 'قلب' },
            'laugh': { emoji: '😂', name: 'ضحكة' },
            'clap': { emoji: '👏', name: 'تصفيق' }
        };
        this.longPressTimer = null;
        this.longPressDelay = 500; // مدة الضغط المطول
        this.currentReactionMenu = null;
        this.isLongPressing = false;
        this.menuVisible = false;
        this.currentButton = null;
        this.init();
    }

    init() {
        this.createReactionMenuHTML();
        this.attachEventListeners();
    }

    createReactionMenuHTML() {
        // إنشاء قائمة ردود الفعل
        const reactionMenu = document.createElement('div');
        reactionMenu.id = 'reaction-menu';
        reactionMenu.className = 'reaction-menu';
        reactionMenu.innerHTML = `
            <div class="reaction-options">
                ${Object.entries(this.reactions).map(([type, data]) => 
                    `<button class="reaction-option" data-reaction="${type}" title="${data.name}">
                        ${data.emoji}
                    </button>`
                ).join('')}
            </div>
        `;
        document.body.appendChild(reactionMenu);
        
        // منع إخفاء القائمة عند التفاعل معها
        reactionMenu.addEventListener('mouseenter', () => {
            this.menuVisible = true;
        });
        
        reactionMenu.addEventListener('mouseleave', () => {
            // تأخير الإخفاء قليلاً للسماح بالتفاعل
            setTimeout(() => {
                if (!this.menuVisible) {
                    this.hideReactionMenu();
                }
            }, 300);
        });
    }

    attachEventListeners() {
        // إضافة مستمعي الأحداث للضغط المطول والنقر العادي
        document.addEventListener('mousedown', this.handleMouseDown.bind(this), true);
        document.addEventListener('mouseup', this.handleMouseUp.bind(this), true);
        document.addEventListener('touchstart', this.handleTouchStart.bind(this), { passive: false, capture: true });
        document.addEventListener('touchend', this.handleTouchEnd.bind(this), { capture: true });
        document.addEventListener('touchcancel', this.handleTouchEnd.bind(this), { capture: true });

        // مستمع لاختيار رد الفعل
        document.addEventListener('click', this.handleReactionClick.bind(this), true);

        // إخفاء القائمة عند النقر خارجها
        document.addEventListener('click', (e) => {
            if (this.menuVisible && !e.target.closest('#reaction-menu') && !e.target.closest('.like-button') && !e.target.closest('.reaction-button')) {
                this.hideReactionMenu();
            }
        });
        
        // إخفاء القائمة عند الضغط على Escape
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && this.menuVisible) {
                this.hideReactionMenu();
            }
        });
    }

    handleMouseDown(e) {
        const likeButton = e.target.closest('.like-button, .reaction-button');
        if (likeButton && !e.target.closest('#reaction-menu')) {
            e.preventDefault();
            e.stopPropagation();
            this.currentButton = likeButton;
            this.startLongPress(likeButton, e);
        }
    }

    handleMouseUp(e) {
        if (this.currentButton) {
            this.endLongPress(e);
        }
    }

    handleTouchStart(e) {
        const likeButton = e.target.closest('.like-button, .reaction-button');
        if (likeButton && !e.target.closest('#reaction-menu')) {
            e.preventDefault();
            e.stopPropagation();
            this.currentButton = likeButton;
            this.startLongPress(likeButton, e.touches[0]);
        }
    }

    handleTouchEnd(e) {
        if (this.currentButton) {
            this.endLongPress(e);
        }
    }

    startLongPress(button, event) {
        this.clearLongPressTimer();
        this.isLongPressing = false;
        
        // إضافة تأثير بصري للضغط المطول
        button.classList.add('long-pressing');
        
        this.longPressTimer = setTimeout(() => {
            this.isLongPressing = true;
            this.showReactionMenu(button, event);
            button.classList.remove('long-pressing');
        }, this.longPressDelay);
    }

    endLongPress(e) {
        this.clearLongPressTimer();
        
        // إزالة التأثير البصري
        if (this.currentButton) {
            this.currentButton.classList.remove('long-pressing');
        }
        
        // إذا لم تظهر قائمة ردود الفعل، قم بتنفيذ الإعجاب العادي
        if (!this.isLongPressing && !this.menuVisible && this.currentButton) {
            this.handleQuickReaction(this.currentButton);
        }
        
        this.isLongPressing = false;
        this.currentButton = null;
    }

    clearLongPressTimer() {
        if (this.longPressTimer) {
            clearTimeout(this.longPressTimer);
            this.longPressTimer = null;
        }
    }

    showReactionMenu(button, event) {
        const menu = document.getElementById('reaction-menu');
        const messageEl = button.closest('.chat-message') || button.closest('[data-id]') || button.closest('[data-post-id]');
        const messageId = button.dataset.messageId || (messageEl ? messageEl.dataset.id : null);
        
        if (!messageId) {
            console.error('لم يتم العثور على معرف الرسالة');
            return;
        }
        
        // إظهار القائمة
        menu.style.display = 'block';
        menu.dataset.targetButton = messageId;
        menu.dataset.targetType = this.getTargetType(button);
        
        // وضع القائمة في منتصف الشاشة
        menu.style.left = '50%';
        menu.style.top = '50%';
        menu.style.transform = 'translate(-50%, -50%)';
        menu.style.position = 'fixed';
        
        // تفعيل القائمة بعد تأخير قصير للسماح بالانتقال
        requestAnimationFrame(() => {
            menu.classList.add('active');
        });
        
        this.menuVisible = true;
        this.currentReactionMenu = menu;
    }

    hideReactionMenu() {
        const menu = document.getElementById('reaction-menu');
        if (menu && this.menuVisible) {
            menu.classList.remove('active');
            this.menuVisible = false;
            
            // إخفاء القائمة بعد انتهاء الانتقال
            setTimeout(() => {
                if (!this.menuVisible) {
                    menu.style.display = 'none';
                }
            }, 300);
            
            this.currentReactionMenu = null;
        }
    }

    handleReactionClick(e) {
        const reactionOption = e.target.closest('.reaction-option');
        if (reactionOption) {
            e.preventDefault();
            e.stopPropagation();
            
            const reactionType = reactionOption.dataset.reaction;
            const menu = document.getElementById('reaction-menu');
            const targetId = menu.dataset.targetButton;
            const targetType = menu.dataset.targetType;
            
            // إضافة تأثير بصري للاختيار
            reactionOption.classList.add('selected');
            
            this.sendReaction(targetId, reactionType, targetType);
            
            // إخفاء القائمة بعد تأخير قصير
            setTimeout(() => {
                reactionOption.classList.remove('selected');
                this.hideReactionMenu();
            }, 200);
        }
    }

    handleQuickReaction(button) {
        const messageEl = button.closest('.chat-message') || button.closest('[data-id]') || button.closest('[data-post-id]');
        const messageId = button.dataset.messageId || (messageEl ? messageEl.dataset.id : null);
        const targetType = this.getTargetType(button);
        
        if (!messageId) {
            console.error('لم يتم العثور على معرف الرسالة');
            return;
        }
        
        // الإعجاب السريع بالقلب (الافتراضي)
        this.sendReaction(messageId, 'heart', targetType);
    }

    getTargetType(button) {
        if (button.closest('.chat-message')) return 'message';
        if (button.closest('.news-post')) return 'news';
        if (button.closest('.complaint-item')) return 'complaint';
        return 'message'; // افتراضي
    }

    async sendReaction(targetId, reactionType, targetType) {
        const formData = new FormData();
        formData.append('reaction_type', reactionType);
        
        let endpoint = '';
        let idField = '';
        
        switch (targetType) {
            case 'message':
                endpoint = 'like_message.php';
                idField = 'message_id';
                break;
            case 'news':
                endpoint = 'news_api.php';
                idField = 'post_id';
                formData.append('action', 'like_post');
                break;
            case 'complaint':
                endpoint = 'complaints_api.php';
                idField = 'complaint_id';
                formData.append('action', 'like_complaint');
                break;
        }
        
        formData.append(idField, targetId);
        
        try {
            const result = await this.apiCall(endpoint, formData);
            if (result.success) {
                this.updateReactionDisplay(targetId, result.data, targetType);
                this.showReactionFeedback(reactionType);
            } else {
                this.showSystemNotification(result.message, 'error');
            }
        } catch (error) {
            console.error('خطأ في إرسال رد الفعل:', error);
            this.showSystemNotification('حدث خطأ في إرسال رد الفعل', 'error');
        }
    }

    updateReactionDisplay(targetId, data, targetType) {
        let targetElement;
        
        switch (targetType) {
            case 'message':
                targetElement = document.querySelector(`[data-id='${targetId}']`);
                break;
            case 'news':
                targetElement = document.querySelector(`[data-post-id='${targetId}']`);
                break;
            case 'complaint':
                targetElement = document.querySelector(`[data-complaint-id='${targetId}']`);
                break;
        }
        
        if (!targetElement) return;
        
        // استخدام الدالة الموجودة في index.html لتحديث عرض ردود الفعل
        if (typeof updateMessageReactionsDisplay === 'function') {
            updateMessageReactionsDisplay(targetElement, { 
                id: targetId, 
                reactions: this.convertReactionsFormat(data.reactions, data.user_reaction)
            });
        } else {
            // تحديث بديل إذا لم تكن الدالة متاحة
            this.fallbackUpdateDisplay(targetElement, data);
        }
    }

    convertReactionsFormat(reactions, userReaction) {
        // تحويل تنسيق ردود الفعل ليتوافق مع النظام الموجود
        const reactionsList = [];
        Object.entries(reactions || {}).forEach(([type, count]) => {
            for (let i = 0; i < count; i++) {
                reactionsList.push({
                    username: i === 0 && userReaction === type ? window.state?.loggedInUser || 'user' : `user${i}`,
                    reaction_type: type,
                    type: type
                });
            }
        });
        return reactionsList;
    }

    fallbackUpdateDisplay(targetElement, data) {
        // تحديث بديل لعرض ردود الفعل
        let reactionsContainer = targetElement.querySelector('.reactions-display');
        if (!reactionsContainer) {
            reactionsContainer = document.createElement('div');
            reactionsContainer.className = 'reactions-display';
            const messageFooter = targetElement.querySelector('.message-footer');
            if (messageFooter) {
                messageFooter.appendChild(reactionsContainer);
            }
        }

        reactionsContainer.innerHTML = '';
        
        if (data.reactions && Object.keys(data.reactions).length > 0) {
            reactionsContainer.style.display = 'flex';
            Object.entries(data.reactions).forEach(([type, count]) => {
                if (count > 0) {
                    const reactionItem = document.createElement('span');
                    reactionItem.className = `reaction-count ${data.user_reaction === type ? 'user-reacted' : ''}`;
                    const emoji = this.reactions[type]?.emoji || '👍';
                    reactionItem.innerHTML = `${emoji} ${count}`;
                    reactionItem.title = `عرض قائمة المتفاعلين`;
                    reactionsContainer.appendChild(reactionItem);
                }
            });
        } else {
            reactionsContainer.style.display = 'none';
        }

        // تحديث زر رد الفعل
        const reactionButton = targetElement.querySelector('.like-button, .reaction-button');
        if (reactionButton) {
            reactionButton.classList.remove('reacted', 'heart-reacted', 'laugh-reacted', 'clap-reacted');
            
            if (data.user_reaction) {
                reactionButton.classList.add('reacted', `${data.user_reaction}-reacted`);
                const emoji = this.reactions[data.user_reaction]?.emoji || '❤️';
                reactionButton.innerHTML = `<i class="fas fa-heart"></i> ${emoji}`;
            } else {
                reactionButton.innerHTML = `<i class="fas fa-heart"></i>`;
            }
        }
    }

    showReactionFeedback(reactionType) {
        const feedback = document.createElement('div');
        feedback.className = 'reaction-feedback';
        feedback.innerHTML = this.reactions[reactionType]?.emoji || '👍';
        document.body.appendChild(feedback);
        
        setTimeout(() => {
            feedback.remove();
        }, 1000);
    }

    async apiCall(endpoint, formData) {
        const response = await fetch(endpoint, {
            method: 'POST',
            body: formData
        });
        return await response.json();
    }

    showSystemNotification(message, type) {
        // استخدام نظام الإشعارات الموجود في التطبيق
        if (typeof showSystemNotification === 'function') {
            showSystemNotification(message, type);
        } else {
            console.log(`${type}: ${message}`);
        }
    }
}

// تهيئة نظام ردود الفعل عند تحميل الصفحة
document.addEventListener('DOMContentLoaded', () => {
    window.reactionSystem = new ReactionSystem();
});

// إضافة دعم للنظام القديم
window.toggleLike = function(messageId, messageEl) {
    if (window.reactionSystem) {
        const button = messageEl.querySelector('.like-button, .reaction-button');
        if (button) {
            window.reactionSystem.handleQuickReaction(button);
        }
    }
};
