/**
 * Client-side pagination for list tables whose rows are loaded via fetch() rather than
 * server-rendered (so includes/ui.php's paginate()/pager_html() can't be used). Renders the
 * same ".table-pager" markup/classes as pager_html() so every list table looks identical
 * whether it's paginated on the server or in the browser.
 *
 * Usage:
 *   var pager = ppClientPaginate(pagerEl, function (pageItems, startIndex) { ...render rows... });
 *   pager.setData(fullList); // called whenever the full list is (re)loaded
 */
(function () {
    function create(pagerEl, renderFn, opts) {
        opts = opts || {};
        var sizes = opts.sizes || [10, 20, 50, 100];
        var per = sizes.indexOf(opts.perPage) !== -1 ? opts.perPage : sizes[1];
        var page = 1;
        var items = [];

        function pageCount() { return Math.max(1, Math.ceil(items.length / per)); }

        function renderPager() {
            if (!pagerEl) return;
            if (!items.length) { pagerEl.innerHTML = ''; return; }
            var p = pageCount();
            if (page > p) page = p;

            var sizeOpts = sizes.map(function (n) {
                return '<option value="' + n + '"' + (n === per ? ' selected' : '') + '>' + n + '</option>';
            }).join('');

            pagerEl.innerHTML =
                '<div class="table-pager">' +
                  '<div>Total Records: ' + items.length + '</div>' +
                  '<div class="pager-size">Rows per page: ' +
                    '<select class="form-select form-select-sm pp-per-size" aria-label="Rows per page">' + sizeOpts + '</select>' +
                  '</div>' +
                  '<div class="pager-nav">' +
                    '<button type="button" class="pager-btn pp-prev' + (page <= 1 ? ' disabled' : '') + '"><i class="fa-solid fa-chevron-left"></i></button>' +
                    '<span>Page ' + page + ' of ' + p + '</span>' +
                    '<button type="button" class="pager-btn pp-next' + (page >= p ? ' disabled' : '') + '"><i class="fa-solid fa-chevron-right"></i></button>' +
                  '</div>' +
                '</div>';

            pagerEl.querySelector('.pp-per-size').addEventListener('change', function (e) {
                per = parseInt(e.target.value, 10) || sizes[1];
                page = 1;
                update();
            });
            pagerEl.querySelector('.pp-prev').addEventListener('click', function () {
                if (page > 1) { page--; update(); }
            });
            pagerEl.querySelector('.pp-next').addEventListener('click', function () {
                if (page < pageCount()) { page++; update(); }
            });
        }

        function update() {
            var start = (page - 1) * per;
            renderFn(items.slice(start, start + per), start);
            renderPager();
        }

        return {
            setData: function (list) {
                items = list || [];
                page = 1;
                update();
            },
            refresh: update
        };
    }

    window.ppClientPaginate = create;
})();
