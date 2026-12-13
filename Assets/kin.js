document.addEventListener('DOMContentLoaded', () => {
    // One submit per form: a double tap must not post twice. The buttons are disabled after the
    // submit event, so the clicked button's intent is still part of the form data.
    const forms = document.querySelectorAll('.kin form');
    for (const form of forms) {
        form.addEventListener('submit', event => {
            if (form.dataset.sent) {
                event.preventDefault();
                return;
            }
            form.dataset.sent = '1';
            setTimeout(() => { for (const button of form.querySelectorAll('button')) button.disabled = true; });
        });
    }
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        for (const form of forms) {
            delete form.dataset.sent;
            for (const button of form.querySelectorAll('button')) button.disabled = false;
        }
    });
    // A rejected form comes back with what was typed; start at the first problem.
    const problem = document.querySelector('.kin [aria-invalid="true"], .kin .kin-alert');
    if (problem) {
        problem.closest('details')?.setAttribute('open', '');
        problem.scrollIntoView({block: 'center'});
        (problem.matches('.kin-alert') ? problem.closest('form').querySelector('textarea, input:not([type=hidden])') : problem)?.focus({preventScroll: true});
    }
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
