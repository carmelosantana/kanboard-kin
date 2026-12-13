document.addEventListener('DOMContentLoaded', () => {
    // Keep partially completed entries in the form when a related field needs attention.
    const editor = document.querySelector('.kin-editor');
    if (editor) {
        const {occasion, special_day} = editor.elements;
        const pairDates = () => {
            special_day.required = occasion.value.trim() !== '';
            occasion.required = special_day.value !== '';
        };
        editor.addEventListener('input', pairDates);
        pairDates();
    }
    const log = document.querySelector('.kin-log');
    if (log) {
        const {day, next_day} = log.elements;
        const setMinimum = () => {
            const date = day.valueAsDate;
            if (date) date.setUTCDate(date.getUTCDate() + 1);
            next_day.min = date ? date.toISOString().slice(0, 10) : '';
        };
        day.addEventListener('input', setMinimum);
        setMinimum();
    }
    const input = document.querySelector('.kin .kin-filter');
    if (!input) return;
    input.hidden = false;
    const filter = () => {
        const text = input.value.trim().toLocaleLowerCase();
        let matches = 0;
        for (const section of document.querySelectorAll('.kin-due, .kin-later')) {
            let visible = 0;
            for (const row of section.querySelectorAll('.kin-row')) {
                row.hidden = !row.querySelector('.kin-name').textContent.toLocaleLowerCase().includes(text);
                if (!row.hidden) visible++;
            }
            section.hidden = text !== '' && !visible;
            section.querySelector('.kin-count').textContent = visible;
            matches += visible;
        }
        document.querySelector('.kin-no-match').hidden = matches > 0;
    };
    input.addEventListener('input', filter);
    window.addEventListener('pageshow', filter);
});
