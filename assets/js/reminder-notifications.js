(function () {
    const notificationsSupported = 'Notification' in window;
    const permissionButton = document.getElementById('enable-notifications-btn');
    let statusElement = document.getElementById('notification-status');
    let controlElement = permissionButton ? permissionButton.parentElement : null;
    const generatedControls = !controlElement;
    let settingsEnabled = true;
    let reminders = [];
    let lastStatus = '';
    const shownInThisPage = new Set();

    if (!controlElement) {
        controlElement = document.createElement('div');
        controlElement.className = 'reminder-notification-controls';
        controlElement.setAttribute('aria-live', 'polite');

        const button = document.createElement('button');
        button.type = 'button';
        button.id = 'enable-notifications-btn';
        button.className = 'btn-notify';
        button.textContent = 'Enable browser notifications';
        controlElement.appendChild(button);

        statusElement = document.createElement('span');
        statusElement.id = 'notification-status';
        statusElement.className = 'notification-status';
        controlElement.appendChild(statusElement);
        document.body.appendChild(controlElement);
    }

    const button = document.getElementById('enable-notifications-btn');

    function updateStatus(message) {
        if (statusElement && message !== lastStatus) {
            statusElement.textContent = message;
            lastStatus = message;
        }
    }

    function showInPageAlert(reminder) {
        let alertList = document.getElementById('browser-reminder-alerts');
        if (!alertList) {
            alertList = document.createElement('div');
            alertList.id = 'browser-reminder-alerts';
            alertList.className = 'browser-reminder-alerts';
            alertList.setAttribute('aria-live', 'assertive');
            document.body.appendChild(alertList);
        }

        const alert = document.createElement('div');
        alert.className = 'browser-reminder-alert';

        const message = document.createElement('p');
        message.textContent = 'Reminder: ' + (reminder.label || 'Scheduled reminder');
        alert.appendChild(message);

        const dismissButton = document.createElement('button');
        dismissButton.type = 'button';
        dismissButton.textContent = 'Dismiss';
        dismissButton.setAttribute('aria-label', 'Dismiss reminder: ' + (reminder.label || 'Scheduled reminder'));
        dismissButton.addEventListener('click', function () {
            alert.remove();
        });
        alert.appendChild(dismissButton);
        alertList.appendChild(alert);
    }

    function wasAlreadyShown(key) {
        if (shownInThisPage.has(key)) return true;
        try {
            return localStorage.getItem(key) === '1';
        } catch (error) {
            return false;
        }
    }

    function markAsShown(key) {
        shownInThisPage.add(key);
        try {
            localStorage.setItem(key, '1');
        } catch (error) {
            // The page-level notification still works when storage is unavailable.
        }
    }

    function requestPermission() {
        if (!settingsEnabled) {
            updateStatus('Notifications are disabled in Settings.');
            return;
        }
        if (!notificationsSupported) {
            updateStatus('This browser does not support desktop notifications. In-page alerts will still appear.');
            return;
        }
        if (Notification.permission === 'denied') {
            updateStatus('Notifications are blocked by your browser. Allow them in this site’s browser settings; in-page alerts will still appear.');
            return;
        }
        if (Notification.permission === 'granted') {
            updateStatus('Browser notifications are enabled.');
            return;
        }

        Notification.requestPermission().then(function (permission) {
            if (permission === 'granted') {
                updateStatus('Browser notifications are enabled.');
            } else if (permission === 'denied') {
                updateStatus('Notifications were blocked. In-page alerts will still appear while Habit Track is open.');
            } else {
                updateStatus('Notification permission was not granted.');
            }
            updatePermissionControls();
        }).catch(function () {
            updateStatus('Could not request notification permission. In-page alerts will still appear.');
        });
    }

    function updatePermissionControls() {
        if (!settingsEnabled) {
            if (button) button.hidden = true;
            if (generatedControls) controlElement.hidden = true;
            updateStatus('Notifications are disabled in Settings.');
            return;
        }

        if (!notificationsSupported) {
            if (button) button.hidden = true;
            updateStatus('This browser does not support desktop notifications. In-page alerts will still appear.');
            return;
        }

        if (Notification.permission === 'granted') {
            if (button) button.hidden = true;
            if (generatedControls) controlElement.hidden = true;
            updateStatus('Browser notifications are enabled.');
        } else if (Notification.permission === 'denied') {
            if (button) button.hidden = true;
            if (generatedControls) controlElement.hidden = false;
            updateStatus('Notifications are blocked by your browser. In-page alerts will still appear.');
        } else {
            if (button) button.hidden = false;
            if (generatedControls) controlElement.hidden = false;
            updateStatus('Enable notifications to receive browser alerts. In-page alerts work while Habit Track is open.');
        }
    }

    function reminderIsDue(reminder, now) {
        const currentTime = String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
        const [reminderHour, reminderMinute] = reminder.time.split(':').map(Number);
        const minutesLate = now.getHours() * 60 + now.getMinutes() - (reminderHour * 60 + reminderMinute);
        if (minutesLate < 0 || minutesLate > 5) return false;

        const today = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0')
            + '-' + String(now.getDate()).padStart(2, '0');
        if (reminder.type === 'once' && reminder.date !== today) return false;
        if (reminder.type === 'weekly' && reminder.weekday !== ((now.getDay() + 6) % 7) + 1) return false;
        return currentTime >= reminder.time;
    }

    function checkReminders() {
        if (!settingsEnabled) return;

        const now = new Date();
        const today = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0')
            + '-' + String(now.getDate()).padStart(2, '0');

        reminders.forEach(function (reminder) {
            if (!reminderIsDue(reminder, now)) return;

            const key = reminder.type === 'once'
                ? 'habit-track-reminder-v2-once-' + reminder.id
                : 'habit-track-reminder-v2-' + reminder.id + '-' + today;
            if (wasAlreadyShown(key)) return;

            showInPageAlert(reminder);
            if (notificationsSupported && Notification.permission === 'granted') {
                try {
                    const notification = new Notification(reminder.label || 'Reminder', {
                        body: 'Your scheduled reminder is due now.',
                    });
                    notification.addEventListener('click', function () {
                        window.focus();
                        notification.close();
                    });
                } catch (error) {
                    updateStatus('Could not show a browser notification. The in-page alert is still visible.');
                }
            }

            markAsShown(key);
        });
    }

    if (button) button.addEventListener('click', requestPermission);

    fetch('/modules/reminders/reminders-feed.php', { credentials: 'same-origin', cache: 'no-store' })
        .then(function (response) {
            if (!response.ok) throw new Error('Reminder request failed: ' + response.status);
            return response.json();
        })
        .then(function (data) {
            settingsEnabled = data.enabled === true;
            reminders = Array.isArray(data.reminders) ? data.reminders : [];
            updatePermissionControls();
            if (settingsEnabled) {
                updateStatus(reminders.length
                    ? reminders.length + ' active reminder(s) loaded. Keep a Habit Track page open.'
                    : 'No active reminders found. Create or resume a reminder to receive alerts.');
            }
            checkReminders();
            window.setInterval(checkReminders, 15000);
        })
        .catch(function () {
            updateStatus('Could not load reminders. Reload this page to try again.');
        });
})();
