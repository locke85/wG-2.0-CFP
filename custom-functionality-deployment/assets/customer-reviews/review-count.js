(() => {
    const requests = new Map();
    const locale = document.documentElement.lang || 'de';
    const countFormat = new Intl.NumberFormat(locale);
    const ratingFormat = new Intl.NumberFormat(locale, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const getStats = (endpoint) => {
        if (!requests.has(endpoint)) {
            requests.set(endpoint, fetch(endpoint, { cache: 'no-store' })
                .then((response) => response.ok ? response.json() : null)
                .catch(() => null));
        }
        return requests.get(endpoint);
    };
    document.querySelectorAll('[data-cfp-review-count]').forEach((link) => {
        getStats(link.dataset.cfpReviewCount).then((data) => {
            if (Number.isSafeInteger(data?.count) && data.count >= 0) {
                const count = link.querySelector('span');
                count.textContent = ' (' + countFormat.format(data.count) + ')';
                count.hidden = false;
            }
        });
    });
    document.querySelectorAll('[data-cfp-review-stat][data-cfp-review-endpoint]').forEach((field) => {
        getStats(field.dataset.cfpReviewEndpoint).then((data) => {
            if (field.dataset.cfpReviewStat === 'count' && Number.isSafeInteger(data?.count) && data.count >= 0) {
                field.textContent = countFormat.format(data.count);
            }
            if (field.dataset.cfpReviewStat === 'rating' && Number.isFinite(data?.rating)) {
                field.textContent = ratingFormat.format(data.rating);
                field.setAttribute('content', data.rating.toFixed(2));
            }
        });
    });
})();
