import './bootstrap';
import * as bootstrap from 'bootstrap';

// Стилі
import 'bootstrap/dist/css/bootstrap.min.css';
import 'bootstrap-icons/font/bootstrap-icons.css';

// Робимо Bootstrap API доступним для inline-скриптів у Blade.
window.bootstrap = bootstrap;

const teamPage = document.querySelector('[data-team-page]');
if (teamPage) {
    import('./team').then(({ initTeamPage }) => initTeamPage(teamPage, bootstrap));
}

// Blade-форми використовують спільний toast; помилки залишаються до дії користувача.
const flashToast = document.querySelector('[data-flash-toast]');
if (flashToast) {
    Promise.all([import('vue'), import('./crm/components/ui/FlashToast.vue')]).then(([{ createApp }, { default: FlashToast }]) => {
        createApp(FlashToast, { notification: JSON.parse(flashToast.dataset.notification) }).mount(flashToast);
    });
}

const aiSettings = document.querySelector('[data-ai-settings]');
if (aiSettings) {
    Promise.all([import('vue'), import('./crm/components/ui/PageToast.vue'), import('./aiSettings')]).then(([{ createApp }, { default: PageToast }, { initAiSettings }]) => {
        const instance = createApp(PageToast).mount(aiSettings.querySelector('[data-page-toast]'));
        initAiSettings(aiSettings, notification => {
            instance.showNotification(notification);
            if (notification.context === 'save' && notification.type === 'success') {
                window.dispatchEvent(new Event('gpt-auth-status-refresh'));
            }
        });
    });
}

const inboxToast = document.querySelector('[data-inbox-toast]');
if (inboxToast) {
    Promise.all([import('vue'), import('./crm/components/ui/PageToast.vue')]).then(([{ createApp }, { default: PageToast }]) => {
        const instance = createApp(PageToast).mount(inboxToast);
        window.addEventListener('inbox-notification', event => instance.showNotification(event.detail));
    });
}

const gptAuthNotice = document.querySelector('[data-gpt-auth-notice]');
if (gptAuthNotice) {
    Promise.all([import('vue'), import('./crm/components/ui/GptAuthNotice.vue')]).then(([{ createApp }, { default: GptAuthNotice }]) => {
        createApp(GptAuthNotice, {
            statusUrl: gptAuthNotice.dataset.statusUrl,
            settingsUrl: gptAuthNotice.dataset.settingsUrl,
        }).mount(gptAuthNotice);
    });
}
