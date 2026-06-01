/**
 * Chat Performance Optimized - Havana Roleplay
 * Improves chat scrolling, message rendering, and mobile performance
 */
(function() {
    'use strict';

    // Debounce utility
    function debounce(fn, delay) {
        let timer;
        return function(...args) {
            clearTimeout(timer);
            timer = setTimeout(() => fn.apply(this, args), delay);
        };
    }

    // Throttle utility
    function throttle(fn, limit) {
        let inThrottle;
        return function(...args) {
            if (!inThrottle) {
                fn.apply(this, args);
                inThrottle = true;
                setTimeout(() => inThrottle = false, limit);
            }
        };
    }

    // Optimize scroll performance
    function optimizeScrolling() {
        const chatMessages = document.getElementById('chat-messages');
        if (!chatMessages) return;

        // Use passive event listeners for scroll
        chatMessages.addEventListener('scroll', throttle(function() {
            // Update scroll position tracking
            const isAtBottom = chatMessages.scrollHeight - chatMessages.clientHeight <= chatMessages.scrollTop + 100;
            chatMessages.dataset.atBottom = isAtBottom;
        }, 100), { passive: true });

        // Smooth scroll to bottom helper
        window.smoothScrollToBottom = function() {
            if (chatMessages) {
                chatMessages.scrollTop = chatMessages.scrollHeight;
            }
        };
    }

    // Optimize image loading
    function optimizeImages() {
        // Lazy load images using Intersection Observer
        if ('IntersectionObserver' in window) {
            const imageObserver = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting) {
                        const img = entry.target;
                        if (img.dataset.src) {
                            img.src = img.dataset.src;
                            img.removeAttribute('data-src');
                        }
                        imageObserver.unobserve(img);
                    }
                });
            }, { rootMargin: '50px' });

            // Observe new images added to chat
            const chatMessages = document.getElementById('chat-messages');
            if (chatMessages) {
                const observer = new MutationObserver((mutations) => {
                    mutations.forEach(mutation => {
                        mutation.addedNodes.forEach(node => {
                            if (node.nodeType === 1) {
                                const images = node.querySelectorAll ? node.querySelectorAll('img[data-src]') : [];
                                images.forEach(img => imageObserver.observe(img));
                            }
                        });
                    });
                });
                observer.observe(chatMessages, { childList: true, subtree: true });
            }
        }
    }

    // Reduce reflows during message batch updates
    function optimizeBatchUpdates() {
        const originalAppendChild = Element.prototype.appendChild;
        const chatMessages = document.getElementById('chat-messages');
        
        if (!chatMessages) return;

        // Track if we're in a batch update
        let batchCount = 0;
        let batchTimeout = null;

        window.startBatchUpdate = function() {
            batchCount++;
        };

        window.endBatchUpdate = function() {
            batchCount = Math.max(0, batchCount - 1);
        };
    }

    // Mobile-specific optimizations
    function mobileOptimizations() {
        if (window.innerWidth > 768) return;

        // Prevent rubber-band scrolling issues on iOS
        document.addEventListener('touchmove', function(e) {
            const chatMessages = document.getElementById('chat-messages');
            if (chatMessages && chatMessages.contains(e.target)) {
                // Allow scrolling within chat
                return;
            }
        }, { passive: true });

        // Fix viewport height on mobile browsers. We set both --vh (legacy)
        // and --chat-vh (used by chat_improved_styles.css) to the actual 1vh
        // value so that 100vh / 100dvh fallback layouts are exact even on
        // browsers that animate the toolbar (iOS Safari, Chrome Android).
        function setVH() {
            const vh = window.innerHeight * 0.01;
            const root = document.documentElement;
            root.style.setProperty('--vh', `${vh}px`);
            root.style.setProperty('--chat-vh', `${vh}px`);
        }
        setVH();
        window.addEventListener('resize', debounce(setVH, 100));
        window.addEventListener('orientationchange', () => setTimeout(setVH, 250));

        // Handle virtual keyboard
        if ('visualViewport' in window) {
            window.visualViewport.addEventListener('resize', throttle(function() {
                const chatForm = document.querySelector('.chat-form-container');
                if (chatForm) {
                    chatForm.style.bottom = '0';
                }
            }, 100));
        }
    }

    // Memory management - clean up old messages
    function setupMessageCleanup() {
        const MAX_MESSAGES = 200;
        const chatMessages = document.getElementById('chat-messages');
        if (!chatMessages) return;

        const cleanupObserver = new MutationObserver(throttle(function() {
            const messages = chatMessages.querySelectorAll('.chat-message');
            if (messages.length > MAX_MESSAGES) {
                const toRemove = messages.length - MAX_MESSAGES;
                for (let i = 0; i < toRemove; i++) {
                    messages[i].remove();
                }
            }
        }, 5000));

        cleanupObserver.observe(chatMessages, { childList: true });
    }

    // Initialize all optimizations
    function init() {
        optimizeScrolling();
        optimizeImages();
        optimizeBatchUpdates();
        mobileOptimizations();
        setupMessageCleanup();
    }

    // Run when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
