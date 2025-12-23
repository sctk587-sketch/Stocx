<?php
require_once __DIR__.'/auth.php';
require_login();
require_admin();

require_once __DIR__.'/db.php';
require_once __DIR__.'/layout.php';

/* ---------- CSRF ---------- */
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf'];

/* ---------- โหลดรายการผู้ใช้ ---------- */
$rows = $db->query("
  SELECT id, username, COALESCE(NULLIF(display_name,''),'') AS display_name, role, created_at
  FROM users
  ORDER BY id ASC
")->fetchAll(PDO::FETCH_ASSOC);

head('จัดการผู้ใช้งาน');
?>
<section class="content-header">
  <div class="container-fluid d-flex justify-content-between align-items-center">
    <h1>จัดการผู้ใช้งาน</h1>
    <button type="button" class="btn btn-primary btn-sm" id="btnOpenCreate">
      <i class="fa fa-plus"></i> เพิ่มผู้ใช้
    </button>
  </div>
</section>

<section class="content">
  <div class="container-fluid">
    <div id="alertArea"></div>

    <div class="card elevate-on-hover">
      <div class="card-body p-0">
        <div class="table-responsive">
          <table class="table table-striped table-hover mb-0" id="usersTable">
            <thead class="thead-light">
              <tr>
                <th style="width:80px">#</th>
                <th>Username</th>
                <th>ชื่อแสดง</th>
                <th style="width:120px">บทบาท</th>
                <th style="width:180px">สร้างเมื่อ</th>
                <th style="width:160px"></th>
              </tr>
            </thead>
            <tbody>
              <?php if (!$rows): ?>
                <tr><td colspan="6" class="text-center p-4 text-muted">ยังไม่มีผู้ใช้</td></tr>
              <?php else: foreach ($rows as $r): ?>
                <?php $isSelf = ((int)$r['id'] === (int)($_SESSION['user']['id'] ?? 0)); ?>
                <tr id="row-<?= (int)$r['id'] ?>">
                  <td><?= (int)$r['id'] ?></td>
                  <td class="u-username"><?= htmlspecialchars($r['username']) ?></td>
                  <td class="u-display"><?= htmlspecialchars($r['display_name'] ?: '-') ?></td>
                  <td class="u-role">
                    <span class="badge badge-<?= $r['role']==='admin'?'danger':'secondary' ?>"><?= htmlspecialchars($r['role']) ?></span>
                  </td>
                  <td class="u-created"><?= htmlspecialchars($r['created_at']) ?></td>
                  <td class="text-right">
                    <button type="button" class="btn btn-outline-primary btn-sm btnEdit" data-id="<?= (int)$r['id'] ?>">
                      <i class="fa fa-edit"></i>
                    </button>
                    <?php if (!$isSelf): ?>
                      <button type="button" class="btn btn-outline-danger btn-sm btnDelete" data-id="<?= (int)$r['id'] ?>">
                        <i class="fa fa-trash"></i>
                      </button>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

  </div>
</section>

<!-- ================= Vanilla Modal ================= -->
<style>
.xmodal-backdrop{position:fixed;inset:0;background:rgba(15,23,42,.38);display:none;z-index:1050}
.xmodal{position:fixed;inset:0;display:none;align-items:center;justify-content:center;z-index:1060}
.xmodal.show,.xmodal-backdrop.show{display:flex}
.xcard{width:100%;max-width:640px;background:#fff;border-radius:20px;box-shadow:0 12px 40px rgba(31,41,55,.18);overflow:hidden}
.xhead{display:flex;justify-content:space-between;align-items:center;padding:.9rem 1.2rem;background:linear-gradient(180deg,#f5f7ff,transparent)}
.xtitle{font-weight:600;margin:0}
.xbody{padding:1rem 1.2rem .6rem}
.xfoot{display:flex;justify-content:space-between;gap:.6rem;padding:.6rem 1.2rem 1rem}
.xclose{border:0;background:transparent;font-size:22px;line-height:1;cursor:pointer}
.xform .form-control{height:48px;border-radius:14px}
.btn-pill{border-radius:999px;padding:.55rem 1.15rem}
</style>

<div id="xbackdrop" class="xmodal-backdrop" aria-hidden="true"></div>
<div id="userModal" class="xmodal" aria-hidden="true" role="dialog">
  <div class="xcard">
    <div class="xhead">
      <h5 id="userModalTitle" class="xtitle">เพิ่มผู้ใช้</h5>
      <button type="button" class="xclose" id="btnCloseModal">&times;</button>
    </div>

    <form id="userForm" class="xform" autocomplete="off">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="id" id="f_id" value="0">

      <div class="xbody">
        <div id="formAlert"></div>

        <div class="form-group">
          <label>Username *</label>
          <input type="text" class="form-control" name="username" id="f_username" required>
        </div>

        <div class="form-group">
          <label>ชื่อแสดง</label>
          <input type="text" class="form-control" name="display_name" id="f_display">
        </div>

        <div class="form-group">
          <label>บทบาท (Role)</label>
          <select class="form-control" name="role" id="f_role">
            <option value="user">user</option>
            <option value="admin">admin</option>
          </select>
        </div>

        <div class="form-group mb-0">
          <label id="pwLabel">รหัสผ่าน *</label>
          <input type="password" class="form-control" name="password" id="f_password" required>
          <small class="text-muted">แนะนำ 12+ ตัวอักษร มีตัวพิมพ์เล็ก/ใหญ่ ตัวเลข และสัญลักษณ์</small>
        </div>
      </div>

      <div class="xfoot">
        <button type="button" class="btn btn-outline-secondary" id="btnCloseModal2">
          <i class="fa fa-times mr-1"></i> ปิด
        </button>
        <button type="button" class="btn btn-primary btn-pill" id="btnSaveUser">
          <i class="fa fa-save mr-1"></i> บันทึก
        </button>
      </div>
    </form>
  </div>
</div>

<script>
(function(){
  const API = './user_api.php';               // ปรับ path ให้ถูกต้องตามโฟลเดอร์จริง
  const CSRF = <?= json_encode($csrf) ?>;
  const SELF_ID = <?= (int)($_SESSION['user']['id'] ?? 0) ?>;

  // ===== helper เรียก API: อ่านเป็น text แล้วค่อย parse JSON (โชว์ error ได้จริง) =====
  async function callAPI(url, opts={}) {
    const res = await fetch(url, {credentials:'same-origin', ...opts});
    const text = await res.text();
    let data;
    try { data = JSON.parse(text); }
    catch (e) {
      const preview = text?.slice(0, 500) || '(empty response)';
      throw new Error('API ไม่ส่ง JSON (อาจเป็น 404/PHP error):\\n' + preview);
    }
    return data;
  }

  // ===== Modal helpers (Vanilla) =====
  const md = document.getElementById('userModal');
  const mb = document.getElementById('xbackdrop');
  function openModal(){ md.classList.add('show'); mb.classList.add('show'); md.setAttribute('aria-hidden','false'); }
  function closeModal(){ md.classList.remove('show'); mb.classList.remove('show'); md.setAttribute('aria-hidden','true'); }

  // ---- DOM refs
  const alertArea = document.getElementById('alertArea');
  const form = document.getElementById('userForm');
  const formAlert = document.getElementById('formAlert');
  const titleEl = document.getElementById('userModalTitle');
  const pwLabel = document.getElementById('pwLabel');

  const f_id = document.getElementById('f_id');
  const f_username = document.getElementById('f_username');
  const f_display = document.getElementById('f_display');
  const f_role = document.getElementById('f_role');
  const f_password = document.getElementById('f_password');

  // ---- Buttons
  document.getElementById('btnOpenCreate').addEventListener('click', openCreate);
  document.getElementById('btnCloseModal').addEventListener('click', closeModal);
  document.getElementById('btnCloseModal2').addEventListener('click', closeModal);
  document.getElementById('btnSaveUser').addEventListener('click', saveUser);

  // Delegate edit/delete buttons
  document.addEventListener('click', (e)=>{
    const bE = e.target.closest('.btnEdit');
    if (bE) { openEdit(bE.dataset.id); return; }
    const bD = e.target.closest('.btnDelete');
    if (bD) { onDelete(bD.dataset.id); return; }
  });

  // ---- Helpers
  function showToast(type, msg){
    alertArea.innerHTML =
      '<div class="alert alert-'+type+' alert-dismissible fade show" role="alert">'+
      msg+'<button type="button" class="close" data-dismiss="alert"><span>&times;</span></button></div>';
  }
  function showFormAlert(type, msg){ formAlert.innerHTML = '<div class="alert alert-'+type+' py-2">'+msg+'</div>'; }
  function clearFormAlert(){ formAlert.innerHTML=''; }
  function escapeHtml(s){ return (s||'').replace(/[&<>"']/g, m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }
  function roleBadge(role){ return '<span class="badge badge-'+(role==='admin'?'danger':'secondary')+'">'+role+'</span>'; }

  // ---- Open create
  function openCreate(){
    titleEl.textContent = 'เพิ่มผู้ใช้';
    f_id.value = 0; f_username.value=''; f_display.value=''; f_role.value='user';
    f_password.value=''; f_password.required = true; pwLabel.textContent='รหัสผ่าน *';
    clearFormAlert(); openModal();
  }

  // ---- Open edit
  async function openEdit(id){
    titleEl.textContent = 'แก้ไขผู้ใช้'; clearFormAlert();
    try{
      const data = await callAPI(API+'?action=show&id='+encodeURIComponent(id));
      if(!data.ok) throw new Error(data.error || 'โหลดข้อมูลไม่สำเร็จ');

      f_id.value = data.user.id;
      f_username.value = data.user.username;
      f_display.value = data.user.display_name || '';
      f_role.value = data.user.role || 'user';
      f_password.value = '';
      f_password.required = false;
      pwLabel.textContent = 'รหัสผ่าน (เว้นว่าง = ไม่เปลี่ยน)';

      openModal();
    }catch(e){ showToast('danger', e.message); }
  }

  // ---- Save (create/update)
  async function saveUser(){
    clearFormAlert();
    const fd = new FormData(form);
    fd.set('csrf', CSRF);
    fd.set('action','save');
    try{
      const data = await callAPI(API, {method:'POST', body: fd});
      if(!data.ok){ showFormAlert('warning', data.error || 'บันทึกไม่สำเร็จ'); return; }
      upsertRow(data.user);
      closeModal();
      showToast('success','บันทึกสำเร็จ');
    }catch(e){ showFormAlert('danger', e.message); }
  }

  // ---- Delete
  async function onDelete(id){
    if(!confirm('ลบผู้ใช้นี้?')) return;
    const fd = new FormData();
    fd.set('csrf', CSRF);
    fd.set('action', 'delete');
    fd.set('id', id);
    try{
      const data = await callAPI(API, {method:'POST', body: fd});
      if(!data.ok){ showToast('warning', data.error || 'ลบไม่สำเร็จ'); return; }
      const tr = document.getElementById('row-'+id);
      if (tr) tr.remove();
      const hasRow = !!document.querySelector('#usersTable tbody tr');
      if (!hasRow){
        document.querySelector('#usersTable tbody').innerHTML =
          '<tr><td colspan="6" class="text-center p-4 text-muted">ยังไม่มีผู้ใช้</td></tr>';
      }
      showToast('success','ลบสำเร็จ');
    }catch(e){ showToast('danger', e.message); }
  }

  // ---- Update/Insert table row
  function upsertRow(u){
    const tbody = document.querySelector('#usersTable tbody');
    let tr = document.getElementById('row-'+u.id);
    const isSelf = (u.id === SELF_ID);
    const btns =
      '<button type="button" class="btn btn-outline-primary btn-sm btnEdit" data-id="'+u.id+'"><i class="fa fa-edit"></i></button>'
      + (isSelf ? '' : ' <button type="button" class="btn btn-outline-danger btn-sm btnDelete" data-id="'+u.id+'"><i class="fa fa-trash"></i></button>');

    if (tr){
      tr.querySelector('.u-username').textContent = u.username;
      tr.querySelector('.u-display').textContent = u.display_name || '-';
      tr.querySelector('.u-role').innerHTML = roleBadge(u.role || 'user');
      tr.querySelector('.u-created').textContent = u.created_at || '';
      tr.querySelector('td.text-right').innerHTML = btns;
    } else {
      const html =
        '<tr id="row-'+u.id+'">'+
          '<td>'+u.id+'</td>'+
          '<td class="u-username">'+escapeHtml(u.username)+'</td>'+
          '<td class="u-display">'+escapeHtml(u.display_name||'-')+'</td>'+
          '<td class="u-role">'+roleBadge(u.role||'user')+'</td>'+
          '<td class="u-created">'+escapeHtml(u.created_at||'')+'</td>'+
          '<td class="text-right">'+btns+'</td>'+
        '</tr>';
      if (tbody.querySelector('.text-muted')) tbody.innerHTML = html;
      else tbody.insertAdjacentHTML('beforeend', html);
    }
  }

  // ปิดโมดัลเมื่อคลิกฉากหลัง
  document.getElementById('xbackdrop').addEventListener('click', closeModal);
})();
</script>

<?php foot(); ?>
