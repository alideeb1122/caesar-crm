(function () {
    'use strict';
    document.querySelectorAll('.executive-dashboard-filters').forEach(function (form) {
        const period = form.querySelector('[name="period"]');
        const dates = form.querySelectorAll('[name="from"], [name="to"]');
        function updateDates() {
            dates.forEach(function (field) { field.disabled = period.value !== 'custom'; });
        }
        period.addEventListener('change', updateDates);
        updateDates();
    });
}());
