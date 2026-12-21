(() => {
    'use strict';

    const severityButtons = Array.from(document.querySelectorAll('[data-severity-filter]'));
    const findings = Array.from(document.querySelectorAll('[data-finding]'));
    const search = document.querySelector('[data-review-search]');
    const searchable = Array.from(document.querySelectorAll('[data-searchable]'));
    const resultCount = document.querySelector('[data-result-count]');

    // Each list of stage findings, with the text its panel holds outside that list.
    const stageLists = new Map();
    for (const finding of document.querySelectorAll('[data-searchable] [data-finding]')) {
        const list = finding.parentElement;
        if (!stageLists.has(list)) {
            const context = Array.from(list.parentElement.children).filter((element) => element !== list);
            stageLists.set(list, context.map((element) => element.textContent).join('\n').toLowerCase());
        }
    }

    let severity = 'all';
    let query = '';

    const refresh = () => {
        let visible = 0;

        for (const finding of findings) {
            const severityMatch = severity === 'all' || finding.dataset.severity === severity;
            const searchMatch = query === '' || finding.textContent.toLowerCase().includes(query)
                || (stageLists.get(finding.parentElement) ?? '').includes(query);
            finding.classList.toggle('hidden', !(severityMatch && searchMatch));
            if (severityMatch && searchMatch) {
                visible++;
            }
        }

        // The heading before a list goes with it when the filter leaves the list empty.
        for (const list of stageLists.keys()) {
            const empty = list.querySelector('[data-finding]:not(.hidden)') === null;
            list.previousElementSibling?.classList.toggle('hidden', empty);
        }

        for (const item of searchable) {
            if (item.matches('[data-finding]')) {
                continue;
            }
            item.classList.toggle('hidden', query !== '' && !item.textContent.toLowerCase().includes(query));
        }

        if (resultCount !== null) {
            resultCount.textContent = `${visible} finding${visible === 1 ? '' : 's'} visible`;
        }
    };

    for (const button of severityButtons) {
        button.addEventListener('click', () => {
            severity = button.dataset.severityFilter || 'all';
            for (const candidate of severityButtons) {
                candidate.setAttribute('aria-pressed', candidate === button ? 'true' : 'false');
            }
            refresh();
        });
    }

    if (search !== null) {
        search.addEventListener('input', () => {
            query = search.value.trim().toLowerCase();
            refresh();
        });
    }

    for (const button of document.querySelectorAll('[data-details-action]')) {
        button.addEventListener('click', () => {
            const shouldOpen = button.dataset.detailsAction === 'open';
            for (const detail of document.querySelectorAll('details')) {
                detail.open = shouldOpen;
            }
        });
    }

    refresh();
})();
