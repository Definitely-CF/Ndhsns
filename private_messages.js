class PrivateMessagesManager {
    constructor() {
        this.currentUser = null;
        this.unreadCount = 0;
        this.pollTimer = null;
        this.notificationSound = null;
        this.init();
    }

    async init() {
        await this.getCurrentUser();
        this.setupNotificationSound();
        await this.updateUnreadCount();
        this.startPolling();
    }

    async getCurrentUser() {
        try {
            const response = await fetch('auth.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'check_session' })
            });
            const data = await response.json();
            if (data.success) {
                this.currentUser = (data.data && data.data.username) || data.username || null;
            }
        } catch (error) {
            console.error('خطأ في الحصول على المستخدم الحالي:', error);
        }
    }

    setupNotificationSound() {
        this.notificationSound = {
            play: () => {
                try {
                    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
                    if (!AudioContextClass) return;
                    const context = new AudioContextClass();
                    const oscillator = context.createOscillator();
                    const gain = context.createGain();
                    oscillator.type = 'sine';
                    oscillator.frequency.value = 720;
                    gain.gain.value = 0.035;
                    oscillator.connect(gain);
                    gain.connect(context.destination);
                    oscillator.start();
                    oscillator.stop(context.currentTime + 0.12);
                } catch (error) {}
            }
        };
    }

    async updateUnreadCount() {
        if (!this.currentUser) return;
        try {
            const response = await fetch('private_messages_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'get_unread_count' })
            });
            const data = await response.json();
            if (!data.success) return;
            const nextCount = Number((data.data && data.data.unread_count) || 0);
            if (nextCount > this.unreadCount && this.notificationSound) {
                this.notificationSound.play();
            }
            this.unreadCount = nextCount;
            this.renderUnreadCount();
        } catch (error) {
            console.error('خطأ في تحديث عدد الرسائل غير المقروءة:', error);
        }
    }

    renderUnreadCount() {
        const badges = document.querySelectorAll('[data-private-messages-count], .private-messages-count');
        badges.forEach((badge) => {
            badge.textContent = this.unreadCount > 99 ? '99+' : String(this.unreadCount);
            badge.style.display = this.unreadCount > 0 ? '' : 'none';
        });
    }

    startPolling() {
        this.stopPolling();
        this.pollTimer = window.setInterval(() => this.updateUnreadCount(), 15000);
    }

    stopPolling() {
        if (this.pollTimer) {
            window.clearInterval(this.pollTimer);
            this.pollTimer = null;
        }
    }
}

window.PrivateMessagesManager = PrivateMessagesManager;

document.addEventListener('DOMContentLoaded', () => {
    if (!window.privateMessagesManager) {
        window.privateMessagesManager = new PrivateMessagesManager();
    }
});
