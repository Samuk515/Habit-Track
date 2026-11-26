document.addEventListener('DOMContentLoaded', () => {
    // Types with no meaningful numeric target — field hides entirely.
    const NO_TARGET_TYPES = ['boolean', 'partial'];
    // time_of_day swaps the input itself to type="time" instead of "number".
    const TIME_TYPES = ['time_of_day'];

    const PLACEHOLDERS = {
        count: 'count',
        duration: 'duration',
        weight: 'weight (kg)',
        distance: 'distance (km)',
        rating: 'rating (1–5)',
        percentage: 'percentage (0–100)',
        steps: 'steps',
        custom: 'value',
        money: 'amount (Rs.)',
        score: 'score',
        volume: 'volume (ml)',
    };

    // querySelectorAll matters here: the Add form and an open Edit
    // form (if any) each have their own .measurement-select, and this
    // needs to control both independently.
    document.querySelectorAll('.measurement-select').forEach((select) => {
        const form = select.closest('form');
        const referenceWrapper = form ? form.querySelector('.target-value-field') : null;
        const referenceInput = referenceWrapper ? referenceWrapper.querySelector('input[name="target_value"]') : null;
        const minimumWrapper = form ? form.querySelector('.target-min-value-field') : null;
        const minimumInput = minimumWrapper ? minimumWrapper.querySelector('input[name="target_min_value"]') : null;
        const maximumWrapper = form ? form.querySelector('.target-max-value-field') : null;
        const maximumInput = maximumWrapper ? maximumWrapper.querySelector('input[name="target_max_value"]') : null;
        const unitWrapper = form ? form.querySelector('.target-unit-field') : null;
        const boundsHelp = form ? form.querySelector('.target-bounds-help') : null;
        if (!referenceWrapper || !referenceInput || !minimumWrapper || !minimumInput
            || !maximumWrapper || !maximumInput || !unitWrapper) return;

        const update = () => {
            const type = select.value;

            if (NO_TARGET_TYPES.includes(type)) {
                referenceWrapper.style.display = 'none';
                minimumWrapper.style.display = 'none';
                maximumWrapper.style.display = 'none';
                unitWrapper.style.display = 'none';
                if (boundsHelp) boundsHelp.style.display = 'none';
                return;
            }

            if (TIME_TYPES.includes(type)) {
                referenceWrapper.style.display = 'block';
                referenceInput.type = 'time';
                minimumWrapper.style.display = 'none';
                maximumWrapper.style.display = 'none';
                unitWrapper.style.display = 'none';
                if (boundsHelp) boundsHelp.style.display = 'none';
            } else {
                referenceWrapper.style.display = 'none';
                minimumWrapper.style.display = 'block';
                maximumWrapper.style.display = 'block';
                minimumInput.placeholder = `Minimum ${PLACEHOLDERS[type] || 'value'} (optional)`;
                maximumInput.placeholder = `Maximum ${PLACEHOLDERS[type] || 'value'} (optional)`;
                minimumInput.min = type === 'rating' ? '1' : '0';
                maximumInput.min = type === 'rating' ? '1' : '0';
                if (type === 'rating') {
                    minimumInput.max = '5';
                    maximumInput.max = '5';
                } else if (type === 'percentage') {
                    minimumInput.max = '100';
                    maximumInput.max = '100';
                } else {
                    minimumInput.removeAttribute('max');
                    maximumInput.removeAttribute('max');
                }
                unitWrapper.style.display = 'block';
                if (boundsHelp) boundsHelp.style.display = 'block';
            }
        };

        select.addEventListener('change', update);
        update(); // correct initial state on page load — matters for
                  // the edit form, which loads with a type already selected
    });
});