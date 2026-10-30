<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/stock.php';
require_login();

$listUrl = url('assets');

layout_start('assetcategoryform');
?>
    <div class="page-head"><div><h3>New Asset Category</h3><div class="desc"><?= h(current_company()['name']) ?></div></div></div>
    <div class="card-pp">
      <form method="post" id="assetCatForm">
      <?= csrf_field() ?>
      <div id="assetCatFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
      <div class="row g-3"><div class="col-12"><label class="form-label">CATEGORY NAME</label><input class="form-control" name="name" value="" placeholder="e.g. Safety Equipment"></div></div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Add Category</button>
        <a class="btn-soft" href="<?= h($listUrl) ?>" style="text-decoration:none">Cancel</a>
      </div>
      </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('assetCatForm');
      var errBox = document.getElementById('assetCatFormError');

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';
        var fd = new FormData(form);
        var payload = { name: fd.get('name') || '' };

        fetch(BASE + '/api/assetcategories.php', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
          body: JSON.stringify(payload)
        })
          .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
          .then(function (res) {
            if (res.ok) {
              window.location.href = '<?= url('assets') ?>';
            } else {
              showError(res.data.error || 'Could not save the asset category.');
            }
          })
          .catch(function () { showError('Could not save the asset category. Please check your connection and try again.'); });
      });
    })();
    </script>
<?php layout_end();
