<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/modules/hrms.php';
require_once __DIR__ . '/../includes/modules/sales.php'; // managed_select_attrs() for the editable Department dropdown
require_login();

$co = current_company();
$shifts = db_scoped('shiftPatterns');
$depts = hrms_departments();

$editId = get('id');
$edit = $editId !== '' ? hrms_emp($editId) : null;
if ($editId !== '' && !$edit) { flash_error('Employee not found'); redirect(url('employees')); }

$v = $edit
    ? ['name' => $edit['name'] ?? '', 'dept' => $edit['dept'] ?? '', 'desig' => $edit['designation'] ?? '', 'shift' => $edit['shiftId'] ?? '',
       'phone' => $edit['phone'] ?? '', 'doj' => $edit['doj'] ?? today(), 'salary' => (string)($edit['salary'] ?? '18000'),
       'address' => $edit['address'] ?? '', 'city' => $edit['city'] ?? '', 'state' => $edit['state'] ?? '', 'pincode' => $edit['pincode'] ?? '',
       'bankName' => $edit['bankName'] ?? '', 'bankBranch' => $edit['bankBranch'] ?? '', 'bankAcc' => $edit['bankAccountNo'] ?? '',
       'bankIfsc' => $edit['bankIfsc'] ?? '', 'bankHolder' => $edit['bankAccountHolder'] ?? '', 'bioId' => $edit['bioId'] ?? '']
    : ['name' => '', 'dept' => '', 'desig' => '', 'shift' => '', 'phone' => '', 'doj' => today(), 'salary' => '18000',
       'address' => '', 'city' => '', 'state' => '', 'pincode' => '',
       'bankName' => '', 'bankBranch' => '', 'bankAcc' => '', 'bankIfsc' => '', 'bankHolder' => '', 'bioId' => ''];

layout_start('empform');
?>
    <div class="page-head"><div><h3><?= $edit ? 'Edit Employee' : 'Add Employee' ?></h3><div class="desc"><?= h($co['name']) ?></div></div></div>
    <div class="card-pp">
    <form id="empForm">
      <div id="empFormError" class="pp-flash pp-flash-error" style="display:none;animation:none"></div>
    <div class="row g-3">
      <div class="col-12"><div class="nav-section" style="margin:0 0 4px">Personal &amp; Job Details</div></div>
      <div class="col-6"><label class="form-label">NAME *</label><input class="form-control" name="name" placeholder="Employee name" value="<?= h($v['name']) ?>" required></div>
      <div class="col-6"><label class="form-label">DEPARTMENT</label><select class="form-select" name="dept" data-placeholder="Select" <?= managed_select_attrs('departments') ?>><option value=""></option><?= options_html($depts, $v['dept']) ?></select></div>
      <div class="col-6"><label class="form-label">DESIGNATION</label><input class="form-control" name="desig" placeholder="e.g. CNC Operator" value="<?= h($v['desig']) ?>"></div>
      <div class="col-6"><label class="form-label">SHIFT</label><select class="form-select" name="shift" data-crud="<?= h(url('pooptions')) ?>" data-crud-key="shift" data-quick-placeholder="Add new shift" data-csrf="<?= h(csrf_token()) ?>"><?php foreach ($shifts as $s): ?><option value="<?= h($s['id']) ?>"<?= $s['id'] === $v['shift'] ? ' selected' : '' ?>><?= h($s['name']) ?> (<?= h($s['startTime'] ?? '') ?>-<?= h($s['endTime'] ?? '') ?>)</option><?php endforeach; ?></select></div>
      <div class="col-4"><label class="form-label">PHONE</label><input class="form-control" name="phone" id="empPhone" maxlength="10" inputmode="numeric" placeholder="10-digit mobile number" value="<?= h($v['phone']) ?>"></div>
      <div class="col-4"><label class="form-label">DATE OF JOINING</label><input type="date" class="form-control" name="doj" value="<?= h($v['doj']) ?>"></div>
      <div class="col-4"><label class="form-label">MONTHLY SALARY (₹)</label><input type="number" step="1" min="0" max="9999999" class="form-control" name="salary" value="<?= h($v['salary']) ?>"></div>
      <div class="col-4"><label class="form-label">BIOMETRIC DEVICE USER ID</label><input class="form-control mono" name="bioId" placeholder="ID enrolled on the fingerprint device" value="<?= h($v['bioId']) ?>"></div>

      <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Address Details</div></div>
      <div class="col-12"><label class="form-label">ADDRESS *</label><input class="form-control" name="address" placeholder="Full residential address" value="<?= h($v['address']) ?>" required></div>
      <div class="col-4"><label class="form-label">CITY *</label><input class="form-control" name="city" placeholder="Enter city" data-combobox="off" autocomplete="off" value="<?= h($v['city']) ?>" required></div>
      <div class="col-4"><label class="form-label">STATE *</label><input class="form-control" name="state" placeholder="Type or select state" data-combobox="state" autocomplete="off" value="<?= h($v['state']) ?>" required></div>
      <div class="col-4"><label class="form-label">PINCODE *</label><input class="form-control mono" name="pincode" maxlength="6" inputmode="numeric" placeholder="641021" value="<?= h($v['pincode']) ?>" required></div>

      <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Bank Details</div></div>
      <div class="col-6"><label class="form-label">BANK NAME</label><input class="form-control" name="bankName" placeholder="e.g. State Bank of India" value="<?= h($v['bankName']) ?>"></div>
      <div class="col-6"><label class="form-label">BRANCH</label><input class="form-control" name="bankBranch" placeholder="Branch name" value="<?= h($v['bankBranch']) ?>"></div>
      <div class="col-6"><label class="form-label">ACCOUNT NUMBER</label><input class="form-control mono" name="bankAcc" id="empBankAcc" maxlength="18" inputmode="numeric" placeholder="Account number" value="<?= h($v['bankAcc']) ?>"></div>
      <div class="col-6"><label class="form-label">IFSC CODE</label><input class="form-control mono" name="bankIfsc" id="empBankIfsc" maxlength="11" placeholder="e.g. SBIN0001234" value="<?= h($v['bankIfsc']) ?>"></div>
      <div class="col-12"><label class="form-label">ACCOUNT HOLDER NAME</label><input class="form-control" name="bankHolder" placeholder="Same as employee name if blank" value="<?= h($v['bankHolder']) ?>"></div>

      <div class="col-12 mt-2"><div class="nav-section" style="margin:0 0 4px">Attachments (ID Proof, Certificates, Photos etc.)</div></div>
      <div class="col-12">
        <input type="file" name="attachments[]" multiple data-filepicker data-max-bytes="2097152">
        <div class="mt-2" style="font-size:11.5px;color:var(--pp-stone-400)"><?= $edit ? 'New files are added to the ' . count($edit['attachments'] ?? []) . ' already on file. ' : '' ?>Files are stored with the employee record (max 2 MB each)</div>
      </div>
    </div>
      <div class="d-flex gap-2 mt-4">
        <button class="btn btn-pp" type="submit"><?= $edit ? 'Save Changes' : 'Add Employee' ?></button>
        <a class="btn-soft" href="<?= h(url('employees')) ?>" style="text-decoration:none">Cancel</a>
      </div>
    </form>
    </div>
    <script>
    (function () {
      var BASE = window.APP_BASE_URL || '';
      var form = document.getElementById('empForm');
      var errBox = document.getElementById('empFormError');
      var isEdit = <?= json_encode((bool)$edit) ?>;
      var empId = <?= json_encode($edit['id'] ?? '') ?>;
      var submitBtn = form.querySelector('button[type=submit]');

      function showError(msg) {
        errBox.textContent = msg;
        errBox.style.display = '';
        errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }

      function readFileAsDataUrl(file) {
        return new Promise(function (resolve, reject) {
          var reader = new FileReader();
          reader.onload = function () { resolve(reader.result); };
          reader.onerror = function () { reject(new Error('Could not read file "' + file.name + '"')); };
          reader.readAsDataURL(file);
        });
      }

      form.addEventListener('submit', function (e) {
        e.preventDefault();
        errBox.style.display = 'none';

        var fd = new FormData(form);
        var fileInput = form.querySelector('input[name="attachments[]"]');
        var files = fileInput && fileInput.files ? Array.prototype.slice.call(fileInput.files) : [];

        submitBtn.disabled = true;

        Promise.all(files.map(function (f) {
          return readFileAsDataUrl(f).then(function (dataUrl) {
            return { name: f.name, type: f.type || 'application/octet-stream', size: f.size, dataUrl: dataUrl };
          });
        })).then(function (newAttachments) {
          var payload = {
            name: fd.get('name') || '',
            dept: fd.get('dept') || '',
            desig: fd.get('desig') || '',
            shift: fd.get('shift') || '',
            phone: fd.get('phone') || '',
            doj: fd.get('doj') || '',
            salary: fd.get('salary') || '',
            bioId: fd.get('bioId') || '',
            address: fd.get('address') || '',
            city: fd.get('city') || '',
            state: fd.get('state') || '',
            pincode: fd.get('pincode') || '',
            bankName: fd.get('bankName') || '',
            bankBranch: fd.get('bankBranch') || '',
            bankAcc: fd.get('bankAcc') || '',
            bankIfsc: fd.get('bankIfsc') || '',
            bankHolder: fd.get('bankHolder') || '',
            newAttachments: newAttachments
          };

          var url = BASE + '/api/employees.php' + (isEdit ? '?id=' + encodeURIComponent(empId) : '');
          var method = isEdit ? 'PUT' : 'POST';

          return fetch(url, {
            method: method,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || '' },
            body: JSON.stringify(payload)
          })
            .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
            .then(function (res) {
              if (res.ok) {
                window.location.href = '<?= h(url('employees')) ?>';
              } else {
                submitBtn.disabled = false;
                showError(res.data.error || 'Could not save the employee.');
              }
            });
        }).catch(function (err) {
          submitBtn.disabled = false;
          showError((err && err.message) || 'Could not save the employee. Please check your connection and try again.');
        });
      });
    })();
    </script>
<?php layout_end();
