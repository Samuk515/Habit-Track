document.addEventListener('DOMContentLoaded', () => {
    // --- Extra-reminder label field toggle ---
    // This block was missing from the live file — it's what makes the
    // label input appear when "Extra" is chosen in the subtask dropdown.
    const select = document.getElementById('reminder-subtask-select');
    const labelWrapper = document.getElementById('reminder-label-wrapper');
    const typeSelect = document.querySelector('select[name="reminder_type"]');
    const onceDateField = document.getElementById('reminder-once-date-field');
    const onceDateInput = document.getElementById('reminder-once-date');
    const weeklyDayField = document.getElementById('reminder-weekly-day-field');
    const weeklyDayInput = document.getElementById('reminder-weekly-day');

    function toggleLabelField() {
        if (!select || !labelWrapper) return;
        labelWrapper.style.display = select.value === 'extra' ? 'block' : 'none';
    }

    if (select && labelWrapper) {
        select.addEventListener('change', toggleLabelField);
        toggleLabelField();
    }

    function toggleScheduleFields() {
        if (!typeSelect) return;
        const isOnce = typeSelect.value === 'once';
        const isWeekly = typeSelect.value === 'weekly';
        if (onceDateField && onceDateInput) {
            onceDateField.style.display = isOnce ? 'block' : 'none';
            onceDateInput.required = isOnce;
        }
        if (weeklyDayField && weeklyDayInput) {
            weeklyDayField.style.display = isWeekly ? 'block' : 'none';
            weeklyDayInput.required = isWeekly;
        }
    }

    if (typeSelect) {
        typeSelect.addEventListener('change', toggleScheduleFields);
        toggleScheduleFields();
    }

    // --- Notifications ---
    const btn = document.getElementById('enable-notifications-btn');
    const status = document.getElementById('notification-status');
    if (!btn || !status) return;

    const reminders = window.ACTIVE_REMINDERS || [];
    const notificationsEnabled = window.NOTIFICATIONS_ENABLED !== false;
    const notificationsSupported = 'Notification' in window;

    if (window.NOTIFICATIONS_ENABLED === false) {
        if (status) status.textContent = 'Notifications are disabled in Settings.';
        if (btn) btn.disabled = true;
        return;
    }

    const notified = new Set();
    let lastCheckAt = null;

    const updateStatus = (msg) => {
        status.textContent = msg;
    };

    const requestPermission = async () => {
        if (!notificationsEnabled) {
            updateStatus('Notifications are disabled in Settings.');
            return;
        }
        if (!notificationsSupported) {
            updateStatus('Notifications not supported in this browser.');
            return;
        }
        if (Notification.permission === 'granted') {
            updateStatus('Notifications enabled.');
            btn.style.display = 'none';
            return;
        }
        try {
            const perm = await Notification.requestPermission();
            if (perm === 'granted') {
                updateStatus('Notifications enabled.');
                btn.style.display = 'none';
            } else {
                updateStatus('Notification permission denied.');
            }
        } catch (error) {
            updateStatus('Unable to enable notifications in this browser.');
        }
    };

    btn.addEventListener('click', requestPermission);

    if (!notificationsEnabled) {
        btn.style.display = 'none';
        updateStatus('Notifications are disabled in Settings.');
    } else if (!notificationsSupported) {
        btn.style.display = 'none';
        updateStatus('Notifications not supported in this browser.');
    } else if (Notification.permission === 'granted') {
        btn.style.display = 'none';
        updateStatus('Notifications enabled.');
    }

    const checkReminders = () => {
        const now = new Date();
        const currentTime = String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
        const today = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0')
            + '-' + String(now.getDate()).padStart(2, '0');
        const previousMinute = new Date(now.getTime() - 60000);
        const previousTime = String(previousMinute.getHours()).padStart(2, '0') + ':' + String(previousMinute.getMinutes()).padStart(2, '0');
        const previousDate = previousMinute.getFullYear() + '-' + String(previousMinute.getMonth() + 1).padStart(2, '0')
            + '-' + String(previousMinute.getDate()).padStart(2, '0');
        const delayedCheck = lastCheckAt !== null && now.getTime() - lastCheckAt <= 90000
            && previousDate === today;

        reminders.forEach((r) => {
            if (r.time !== currentTime && !(delayedCheck && r.time === previousTime)) return;

            if (r.type === 'once' && r.date !== today) return;
            if (r.type === 'weekly' && r.weekday !== ((now.getDay() + 6) % 7) + 1) return;

            const key = r.type === 'once'
                ? 'habit-track-reminder-once-' + r.id
                : 'habit-track-reminder-' + r.id + '-' + today;
            if (localStorage.getItem(key) === '1') return;
            if (notified.has(key)) return;
            notified.add(key);

            if (notificationsEnabled && notificationsSupported && Notification.permission === 'granted') {
                new Notification(r.label || 'Reminder', {
                    body: r.time + ' · ' + r.type,
                    icon: '/assets/images/icon.png',
                });
                localStorage.setItem(key, '1');
            }
        });
        lastCheckAt = now.getTime();
    };

    checkReminders();
    setInterval(checkReminders, 30000);
});