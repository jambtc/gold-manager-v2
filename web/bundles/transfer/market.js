(function () {
    function formatRemaining(seconds, node) {
        var remaining = Math.max(0, seconds);
        var days = Math.floor(remaining / 86400);
        var hours = Math.floor((remaining % 86400) / 3600);
        var minutes = Math.floor((remaining % 3600) / 60);
        var secs = remaining % 60;
        var parts = [];
        if (days > 0) {
            parts.push(days + (node.dataset.daysUnit || 'd'));
        }
        if (hours > 0 || days > 0) {
            parts.push(hours + (node.dataset.hoursUnit || 'h'));
        }
        if (minutes > 0 || hours > 0 || days > 0) {
            parts.push(minutes + (node.dataset.minutesUnit || 'm'));
        }
        parts.push(secs + (node.dataset.secondsUnit || 's'));
        return parts.join(' ');
    }

    function updateListingCountdowns() {
        var now = Math.floor(Date.now() / 1000);
        document.querySelectorAll('.listing-countdown[data-expires]').forEach(function (node) {
            var expires = parseInt(node.dataset.expires || '0', 10);
            var remaining = expires - now;
            if (!expires || remaining <= 0) {
                node.textContent = node.dataset.expired || '';
                node.classList.remove('text-warning');
                node.classList.add('text-danger');
                return;
            }
            node.textContent = formatRemaining(remaining, node);
        });
    }

    updateListingCountdowns();
    window.setInterval(updateListingCountdowns, 1000);

    function isInteractive(target) {
        return Boolean(target.closest('a, button, form, input, select, textarea, label'));
    }

    document.querySelectorAll('[data-listing-url]').forEach(function (row) {
        function openListing() {
            var url = row.dataset.listingUrl;
            if (url) {
                window.location.assign(url);
            }
        }

        row.addEventListener('click', function (event) {
            if (!isInteractive(event.target)) {
                openListing();
            }
        });
        row.addEventListener('keydown', function (event) {
            if ((event.key === 'Enter' || event.key === ' ') && !isInteractive(event.target)) {
                event.preventDefault();
                openListing();
            }
        });
    });

    document.querySelectorAll('[data-market-confirm-form]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.confirmed === '1') {
                return;
            }
            event.preventDefault();
            var message = form.dataset.confirmMessage || '';
            if (typeof window.gmConfirm !== 'function') {
                return;
            }
            window.gmConfirm(message).then(function (confirmed) {
                if (!confirmed) {
                    return;
                }
                form.dataset.confirmed = '1';
                form.submit();
            });
        });
    });
}());
