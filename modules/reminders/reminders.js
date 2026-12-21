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

});