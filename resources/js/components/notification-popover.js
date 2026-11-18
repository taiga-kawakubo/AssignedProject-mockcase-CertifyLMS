
export function initNotificationPopover(){
    const trigger = document.querySelector('[data-notification-popover-trigger]');
    const panel = document.querySelector('[data-notification-popover-panel]');
    const markAll = document.querySelector('[data-notification-popover-mark-all]');


    if(! trigger || ! panel) {
        return ;
    }

    const allTab = panel.querySelector('[data-notification-popover-tab="all"]');
    const unreadTab = panel.querySelector('[data-notification-popover-tab="unread"]');
    const rowTemplate = panel.querySelector('[data-notification-popover-row-template]');
    const itemsElement = panel.querySelector('[data-notification-popover-items]');
    const emptyElement = panel.querySelector('[data-notification-popover-empty]');
    const errorElement = panel.querySelector('[data-notification-popover-error]');
    const unreadCountElement = panel.querySelector('[data-notification-popover-unread-count]')
    const badgeElement = document.querySelector('[data-notification-popover-badge]')


    let allNotifications = [];
    let unreadNotifications = [];

    trigger.addEventListener('click', async () => {
        const willOpen = panel.classList.contains('hidden')

        if(willOpen) {
            panel.classList.remove('hidden', 'opacity-0')
            panel.style.display = 'flex';
            trigger.setAttribute('aria-expanded', true);

            // 前回のエラー表示を隠す
            errorElement.textContent = '通知を読み込めませんでした。時間をおいて再度お試しください。';
            errorElement.classList.add('hidden');

            try{
                const response = await fetch('/api/v1/notifications');

                if (!response.ok) {
                    errorElement.classList.remove('hidden');
                    console.error(`通知を取得できませんでした: ${response.status}`);
                    return;
                }

                const payload = await response.json();
                allNotifications = payload.data;
                unreadNotifications = payload.unread_notifications;

                allTab.setAttribute('aria-selected', 'true');
                unreadTab.setAttribute('aria-selected', 'false');
                renderNotifications(allNotifications); 

                const unreadCount = payload.unread_count;
                trigger.setAttribute('aria-label', `通知 (${unreadCount} 件未読)`);
                unreadCountElement.textContent = String(unreadCount);

                // ベル横のバッジも、同じ未読件数で更新する
                badgeElement.textContent = unreadCount > 99 ? '99+' : String(unreadCount);
                badgeElement.classList.toggle('hidden', unreadCount === 0);

            } catch (error) {
                errorElement.classList.remove('hidden');
                console.error('通知の取得に失敗しました', error);
            }
        } else {
            panel.classList.add('hidden', 'opacity-0')
            panel.style.display = 'none';
            trigger.setAttribute('aria-expanded', 'false');
        }
    });

        allTab.addEventListener('click', () => {
            allTab.setAttribute('aria-selected', 'true');
            unreadTab.setAttribute('aria-selected', 'false');
            renderNotifications(allNotifications);
        });

        unreadTab.addEventListener('click', () => {
            allTab.setAttribute('aria-selected', 'false');
            unreadTab.setAttribute('aria-selected', 'true');

            renderNotifications(unreadNotifications);
        });

    // 全件を取得するか未読のみを取得するか分類するメソッド。
    // 渡された通知の配列を、ポップオーバーの一覧に表示する。
    function renderNotifications(notification) {
        itemsElement.replaceChildren();

        emptyElement.classList.toggle('hidden', notification.length > 0);

        notification.forEach((notification) => {
            const row = rowTemplate.content.cloneNode(true);
            const linkElement = row.querySelector('[data-notification-popover-row]');
            linkElement.setAttribute('data-notification-id', notification.id);

            const isUnread = notification.read_at === null;
            const dotElement = row.querySelector('[data-notification-popover-row-dot]');
            dotElement.classList.toggle('hidden', !isUnread);

            const titleElement = row.querySelector('[data-notification-popover-row-title]');
            const messageElement = row.querySelector('[data-notification-popover-row-message]');
            titleElement.textContent = notification.title;
            messageElement.textContent = notification.message;

            const timeElement = row.querySelector('[data-notification-popover-row-time]');
            const createdAtMs = new Date(notification.created_at).getTime();
            const elapsedMs = Date.now() - createdAtMs;
            const elapsedMinutes = Math.floor(elapsedMs  / 60_000);
            timeElement.textContent = `${elapsedMinutes}分前`;

            linkElement.classList.toggle('bg-primary-50/30', isUnread);
            itemsElement.append(row);

            linkElement.addEventListener('click', async (event) =>{
                event.preventDefault();

                const csrfToken = document.querySelector('meta[name="csrf-token"]').content;

                try {
                    const response = await fetch(`/api/v1/notifications/${notification.id}/read`, {
                        method: 'post',
                        headers: {
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        }
                    });

                    if (!response.ok) {
                        errorElement.textContent = '通知を既読にできませんでした。通信状況を確認してもう一度お試しください。';
                        errorElement.classList.remove('hidden');
                        console.error(`通知を既読にできませんでした: ${response.status}`);
                        return;
                    }
                    const data = await response.json();
                    const url = data.url;
                    window.location.assign(url);
                } catch (error) {
                    errorElement.textContent = '通知を既読にできませんでした。通信状況を確認してもう一度お試しください。';
                    errorElement.classList.remove('hidden');
                    console.error('通知を開けませんでした', error);
                }
            });
        });
    }

    //全件既読ボタンが押された際に全件既読を行う。
    markAll.addEventListener('click', async () => {
        const csrfToken = document.querySelector('meta[name="csrf-token"]').content;

        errorElement.classList.add('hidden');

        try {
            const response = await fetch('/api/v1/notifications/read-all', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                }
            });

            if (!response.ok) {
                errorElement.textContent = '通知を既読にできませんでした。通信状況を確認してもう一度お試しください。';
                errorElement.classList.remove('hidden');
                console.error(`全件既読に失敗しました: ${response.status}`);
                return;
            }

            const readAt = new Date().toISOString();

            allNotifications.forEach((notification) => {
                if(notification.read_at === null){
                    notification.read_at = readAt;
                }
            });
            unreadNotifications = [];

            const isUnreadTabSelected = unreadTab.getAttribute('aria-selected') === 'true';

            renderNotifications(isUnreadTabSelected ? unreadNotifications : allNotifications);

            unreadCountElement.textContent = '0';
            trigger.setAttribute('aria-label', `通知 (0 件未読)`);
            //ベルの隣にある数字も0とし隠す。
            badgeElement.textContent = '0';
            badgeElement.classList.add('hidden');

        } catch (error) {
            errorElement.textContent = '通知を既読にできませんでした。通信状況を確認してもう一度お試しください。';
            errorElement.classList.remove('hidden');
            console.error('通知を既読にできませんでした', error);
        }
    });
}


