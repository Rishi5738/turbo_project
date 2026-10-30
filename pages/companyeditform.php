<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/core.php';
core_guard('settings');

$companyId = (is_post() ? post('companyId') : '') ?: get('companyEditId') ?: get('id');
$c = null;
foreach (user_companies() as $uc) if ($uc['id'] === $companyId) $c = $uc;
if (!$c) {
    flash_error('Company not found');
    redirect(url('settings'));
}

$errors = [];
if (is_post()) {
    csrf_verify();
    $in = ['name' => post('editCompanyName'), 'contact' => post('editCompanyContact'), 'gstin' => strtoupper(trim((string)post('editCompanyGstin'))),
           'phone' => preg_replace('/\D/', '', (string)post('editCompanyPhone')), 'email' => trim((string)post('editCompanyEmail')), 'address' => post('editCompanyAddress'), 'tagline' => post('editCompanyTagline')];
    $errors = core_company_validate($in);
    $logo = null;
    $f = $_FILES['companyLogo'] ?? null;
    if ($f && !is_array($f['error']) && $f['error'] !== UPLOAD_ERR_NO_FILE) {
        $mime = ($f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'])) ? (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) : '';
        if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 2 * 1024 * 1024) {
            $errors[] = 'Logo must be an image of 2 MB or less';
        } elseif (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true) || !@getimagesize($f['tmp_name'])) {
            $errors[] = 'Logo must be a PNG, JPG, GIF or WEBP image';
        } else {
            $logo = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($f['tmp_name']));
        }
    }
    if (!$errors) {
        $sql = 'UPDATE companies SET name=?, contactPerson=?, gstin=?, phone=?, address=?, email=?, tagline=?' . ($logo !== null ? ', logo=?' : '') . ' WHERE id=?';
        $args = [$in['name'], $in['contact'], $in['gstin'], $in['phone'], $in['address'], $in['email'], $in['tagline']];
        if ($logo !== null) $args[] = $logo;
        $args[] = $companyId;
        get_pdo()->prepare($sql)->execute($args);
        flash_success($in['name'] . ' details updated');
        redirect(url('settings'));
    }
    // keep the user's input in the form (logo preview keeps the saved logo)
    $c = ['name' => $in['name'], 'contactPerson' => $in['contact'], 'gstin' => $in['gstin'], 'phone' => $in['phone'],
          'email' => $in['email'], 'address' => $in['address'], 'tagline' => $in['tagline']] + $c;
}

layout_start('settings');
foreach ($errors as $e) echo '<div class="alert alert-danger">' . h($e) . '</div>';
?>
    <div class="page-head"><div><h3>Edit Company — <?= h(company($companyId)['name'] ?? $c['name']) ?></h3><div class="desc"><?= h(current_company()['name']) ?></div></div></div>
    <form method="post" action="<?= h(url('companyeditform')) ?>" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="companyId" value="<?= h($companyId) ?>">
    <div class="card-pp">
      <div class="row g-3">
        <div class="col-12">
          <label class="form-label">COMPANY LOGO</label>
          <div class="d-flex align-items-center gap-3">
<?php
$origLogoHtml = !empty($c['logo'])
    ? '<img class="company-logo" id="companyLogoImg" src="' . h($c['logo']) . '" alt="" title="Click to view" style="width:64px;height:64px;cursor:zoom-in">'
    : '<div class="company-logo company-logo-fallback" style="width:64px;height:64px;font-size:16px;background:' . h(($c['color'] ?? '') ?: '#78716c') . '">' . h($c['code']) . '</div>';
?>
            <div id="companyLogoPreview" style="flex:none" data-original="<?= h($origLogoHtml) ?>">
              <?= $origLogoHtml ?>
            </div>
            <div id="companyLogoField" style="flex:1;min-width:0;max-width:560px">
              <input type="file" name="companyLogo" accept="image/*" data-filepicker data-max-bytes="2097152">
            </div>
          </div>
        </div>
        <div class="col-8"><label class="form-label">COMPANY NAME *</label><input class="form-control" name="editCompanyName" value="<?= h($c['name']) ?>" required></div>
        <div class="col-4"><label class="form-label">CODE</label><input class="form-control mono" value="<?= h($c['code']) ?>" disabled></div>
        <div class="col-6"><label class="form-label">CONTACT PERSON</label><input class="form-control" name="editCompanyContact" value="<?= h($c['contactPerson'] ?? '') ?>" placeholder="e.g. Owner / Chief Executive name"></div>
        <div class="col-6"><label class="form-label">GSTIN</label><input class="form-control mono" name="editCompanyGstin" id="editCompanyGstin" maxlength="15" value="<?= h($c['gstin'] ?? '') ?>" placeholder="15-digit GSTIN (e.g. 33AAAAA0000A1Z5)"></div>
        <div class="col-6"><label class="form-label">PHONE</label><input class="form-control" name="editCompanyPhone" id="editCompanyPhone" maxlength="10" inputmode="numeric" placeholder="10-digit mobile number" value="<?= h($c['phone'] ?? '') ?>"></div>
        <div class="col-6"><label class="form-label">EMAIL</label><input type="email" class="form-control" name="editCompanyEmail" id="editCompanyEmail" placeholder="company@example.com" value="<?= h($c['email'] ?? '') ?>"></div>
        <div class="col-12"><label class="form-label">ADDRESS</label><textarea class="form-control" name="editCompanyAddress" rows="2"><?= h($c['address'] ?? '') ?></textarea></div>
        <div class="col-12"><label class="form-label">TAGLINE / BUSINESS LINE</label><input class="form-control" name="editCompanyTagline" value="<?= h($c['tagline'] ?? '') ?>" placeholder="e.g. Manufacturers of Steel Forgings &amp; CNC Machining"></div>
      </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit">Save Changes</button>
        <a class="btn-soft" href="<?= h(url('settings')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </div>
    </form>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var preview = document.getElementById('companyLogoPreview');
  function bindClick() {
    var img = document.getElementById('companyLogoImg');
    if (img) img.addEventListener('click', function () { if (window.ppPreview) window.ppPreview({ url: img.src, name: 'Company Logo.png' }); });
  }
  bindClick();
  var input = document.querySelector('input[name="companyLogo"]');
  var box = input ? input.closest('.fp') : null;
  if (input && preview) {
    input.addEventListener('fp:change', function (e) {
      var files = e.detail.files;
      if (box) box.classList.toggle('fp-hide-list', files.length > 0);
      if (!files.length) {
        preview.innerHTML = preview.dataset.original;
        bindClick();
        return;
      }
      var reader = new FileReader();
      reader.onload = function () {
        preview.innerHTML = '<img class="company-logo" id="companyLogoImg" src="' + reader.result + '" alt="" style="width:64px;height:64px;cursor:zoom-in" title="Click to view">';
        bindClick();
      };
      reader.readAsDataURL(files[0]);
    });
  }
});
</script>
<?php layout_end();
