(() => {
    'use strict';

    const severityButtons = Array.from(document.querySelectorAll('[data-severity-filter]'));
    const findings = Array.from(document.querySelectorAll('[data-finding]'));
    const search = document.querySelector('[data-review-search]');
    const searchable = Array.from(document.querySelectorAll('[data-searchable]'));
    const resultCount = document.querySelector('[data-result-count]');
    // A search that matches a stage itself (its name, summary or observations), but none of the findings listed under
    // it, keeps all of them.
    const lists = Array.from(document.querySelectorAll('[data-finding-list]')).map((list) => ({
        list,
        findings: Array.from(list.querySelectorAll('[data-finding]')),
        stageText: Array.from(list.parentElement.children).filter((part) => part !== list).map((part) => part.textContent.toLowerCase()),
    }));

    let severity = 'all';
    let query = '';

    const refresh = () => {
        let visible = 0;
        const matches = (finding) => finding.textContent.toLowerCase().includes(query);
        const ofMatchingStage = new Set(lists.filter(({ findings: listed, stageText }) => !listed.some(matches)
            && stageText.some((text) => text.includes(query))).flatMap((entry) => entry.findings));

        for (const finding of findings) {
            const severityMatch = severity === 'all' || finding.dataset.severity === severity;
            const searchMatch = query === '' || ofMatchingStage.has(finding) || matches(finding);
            finding.classList.toggle('hidden', !(severityMatch && searchMatch));
            if (severityMatch && searchMatch) {
                visible++;
            }
        }

        // The heading goes with its last visible finding.
        for (const { list, findings: listed } of lists) {
            list.classList.toggle('hidden', listed.every((finding) => finding.classList.contains('hidden')));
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
