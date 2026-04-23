<?php
/**
 * backdate_pos_screen.php
 * Minimal Backdate POS screen:
 * - patient header
 * - inventory search (same simple_search.php)
 * - order summary (no price, no proceed)
 * - backdate date picker
 * - Save Backdated Entry (persists to DB via backdate_save.php)
 */

require_once(dirname(__FILE__) . "/../globals.php");

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Core\Header;

$pid = isset($_GET['pid']) ? (int)$_GET['pid'] : 0;

$csrf = CsrfUtils::collectCsrfToken();

$patient = null;

if (!empty($pid)) {
    $res = sqlStatement(
        "SELECT pid, fname, mname, lname, DOB, sex, phone_cell
         FROM patient_data
         WHERE pid = ?",
        [$pid]
    );
    $patient = sqlFetchArray($res) ?: null;
}


?>
<!DOCTYPE html>
<html>
<head>
    <?php Header::setupHeader(['jquery', 'bootstrap', 'font-awesome']); ?>
    <title><?php echo xlt('Backdate'); ?></title>

 <style>
    /* =========================
       Match POS (pos_modal.php)
       ========================= */

    body {
        background: #f5f6fa;
    }

    .page-wrap {
        max-width: 1200px;
        margin: 24px auto;
        padding: 0 15px;
    }

    /* Title row (match POS spacing + weight) */
    .title-row {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        margin-bottom: 14px;
    }

    h1 {
        font-size: 44px;
        margin: 0;
        font-weight: 800;
        color: #111827;
        line-height: 1.1;
    }

    .subtitle {
        margin-top: 8px;
        color: #6b7280;
        font-size: 18px;
        font-weight: 500;
    }

    /* Back button (match POS hover feel) */
    .btn-back {
        border: 1px solid #d1d5db;
        background: #eef2f7;
        color: #374151;
        padding: 10px 14px;
        border-radius: 12px;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        transition: all 0.25s ease;
    }
    .btn-back:hover {
        background: #e9ecef;
        transform: translateY(-1px);
        box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        border-color: #adb5bd;
    }

    /* Base card = same padding/shadow feel as POS sections */
    .card {
        background: #fff;
        border-radius: 16px;
        border: 1px solid #e5e7eb;
        box-shadow: 0 2px 10px rgba(0,0,0,0.06);
        transition: all 0.25s ease;
    }

    /* Hover elevation like POS (subtle lift) */
    .card:hover {
        transform: translateY(-2px);
        box-shadow: 0 10px 25px rgba(0,0,0,0.10);
    }

    /* -------------------------
       Patient summary bar (POS)
       ------------------------- */
    .patient-bar {
        margin-top: 22px;
        padding: 15px 20px;                 /* POS-like padding */
        border-left: 4px solid #007bff;     /* POS border-left */
        background: #f8f9fa;                /* POS light strip */
        border-radius: 8px;                 /* POS radius */
        box-shadow: none;                   /* POS bar is flatter */
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 60px;                          /* POS gap */
        flex-wrap: nowrap;                  /* FORCE one-row */
        overflow-x: auto;                   /* if screen is narrow */
        white-space: nowrap;
    }

    /* Name block (bold like POS) */
    .patient-name {
        font-weight: 800;
        font-size: 30px;
        color: #2c2c2c;
        margin-right: 10px;
        flex: 0 0 auto;
    }

    /* Each info item (Mobile/DOB/Gender) */
    .muted {
        color: #555;
        font-weight: 600;
        font-size: 20px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        flex: 0 0 auto;
    }

    /* Value bold (THIS is what you want) */
    .pill {
        color: #333;
        font-weight: 800;   /* bold values like POS */
        font-size: 20px;
    }

    /* -------------------------
       Search section (POS exact)
       ------------------------- */
    .search-card {
        margin-top: 18px;
        padding: 0; /* POS search uses its own container spacing */
    }

    .search-wrap {
        position: relative;
        padding: 20px; /* match POS section padding */
    }

    .search-input {
        width: 100%;
        padding: 20px 20px 20px 50px;
        font-size: 20px;
        border: 1px solid #e9ecef;
        border-radius: 10px;
        background: #fff;
        outline: none;
        transition: all 0.3s ease;
    }

    .search-input:focus {
        border-color: #007bff;
        box-shadow: 0 0 0 3px rgba(0,123,255,0.1);
    }

    .search-wrap .fa-search {
        position: absolute;
        left: 38px;
        top: 50%;
        transform: translateY(-50%);
        color: #6c757d;
        font-size: 20px;
    }

    /* Search dropdown (POS feel) */
    .dropdown-results {
        margin: 0 20px 20px 20px;
        border: 1px solid #e9ecef;
        border-radius: 10px;
        background: white;
        box-shadow: 0 5px 20px rgba(0,0,0,0.1);
        max-height: 350px;
        overflow-y: auto;
        display: none;
    }

    .dropdown-itemx {
        padding: 15px 20px;
        cursor: pointer;
        border-bottom: 1px solid #f8f9fa;
        transition: background 0.2s ease;
    }

    .dropdown-itemx:hover {
        background: #f8f9fa;
    }

    .item-title {
        font-weight: 800;
        color: #333;
        font-size: 18px;
        margin-bottom: 4px;
    }

    .item-sub {
        font-size: 13px;
        color: #6c757d;
    }

    /* -------------------------
       Order Summary (POS padding)
       ------------------------- */
    .summary-card {
        margin-top: 18px;
        padding: 30px;
    }

    .summary-title {
        font-size: 32px;
        font-weight: 800;
        color: #333;
        margin: 0 0 20px 0;
    }

    .top-controls {
        margin-top: 10px;
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        gap: 16px;
        flex-wrap: wrap;
    }

    .date-block label {
        display: block;
        font-weight: 800;
        color: #333;
        margin-bottom: 8px;
        font-size: 18px;
    }

    .date-block input {
        border: 1px solid #e9ecef;
        border-radius: 10px;
        padding: 14px 16px;
        font-size: 18px;
        min-width: 240px;
        outline: none;
    }

    /* Save button (POS-ish green CTA) */
    .btn-save {
        background: #16a34a;
        color: #fff;
        border: none;
        padding: 14px 18px;
        border-radius: 12px;
        font-weight: 800;
        font-size: 16px;
        display: inline-flex;
        align-items: center;
        gap: 10px;
        transition: all 0.25s ease;
    }

    .btn-save:hover {
        transform: translateY(-1px);
        box-shadow: 0 8px 18px rgba(22,163,74,0.25);
    }

    .btn-save:disabled {
        opacity: 0.5;
        cursor: not-allowed;
        box-shadow: none;
        transform: none;
    }

    /* table */
    table {
        width: 100%;
        border-collapse: collapse;
    }

    thead th {
        text-align: left;
        padding: 14px 10px;
        font-size: 14px;
        color: #6b7280;
        border-bottom: 1px solid #eef2f7;
        letter-spacing: .02em;
        font-weight: 800;
    }

    tbody td {
        padding: 14px 10px;
        border-bottom: 1px solid #f3f4f6;
        vertical-align: middle;
        color: #111827;
        font-size: 16px;
        font-weight: 600;
    }

    tbody tr:last-child td {
        border-bottom: none;
    }

    .qty-input {
        width: 120px;
        border-radius: 10px;
        border: 1px solid #e9ecef;
        padding: 12px 12px;
        font-size: 16px;
        outline: none;
        transition: all 0.2s ease;
    }

    .qty-input:focus {
        border-color: #007bff;
        box-shadow: 0 0 0 3px rgba(0,123,255,0.1);
    }

    .empty-row {
        color: #6b7280;
        padding: 18px 10px;
        font-weight: 600;
    }

    /* Messages */
    .msg {
        margin-top: 12px;
        display: none;
        padding: 12px 14px;
        border-radius: 12px;
        font-weight: 700;
    }

    .msg.ok {
        background: #ecfdf5;
        color: #065f46;
        border: 1px solid #a7f3d0;
    }

    .msg.err {
        background: #fef2f2;
        color: #991b1b;
        border: 1px solid #fecaca;
    }
    /* FORCE patient header into ONE ROW like POS */
.patient-bar{
  display: flex !important;
  flex-direction: row !important;
  align-items: center !important;
  justify-content: flex-start !important;
  flex-wrap: nowrap !important;     /* do not wrap */
  text-align: left !important;      /* prevent center stacking */
  gap: 60px !important;             /* POS spacing */
}

/* Make each block behave inline (not full-width) */
.patient-bar > div{
  flex: 0 0 auto !important;
  width: auto !important;
  margin: 0 !important;
}

/* Prevent Mobile/DOB/Gender from breaking into new lines */
.patient-bar .muted,
.patient-bar .pill,
.patient-bar .patient-name{
  white-space: nowrap !important;
}

/* If screen becomes small, allow horizontal scroll instead of wrapping */
.patient-bar{
  overflow-x: auto !important;
}


/*Here is the code for disbaleing search items with no lot */
.dropdown-itemx.disabled {
  opacity: 0.55;
  cursor: not-allowed;
  pointer-events: none; /* <-- makes it unclickable */
}

.nolot-badge{
  margin-left: 8px;
  font-size: 12px;
  padding: 2px 8px;
  border-radius: 10px;
  background: #f8d7da;
  color: #721c24;
  font-weight: 600;
}



</style>


</head>

<body>
<div class="page-wrap">

    <div class="title-row">
        <div>
            <h3><?php echo xlt('Backdate'); ?></h3>
            <div class="subtitle"><?php echo xlt('Search inventory and add to Order Summary.'); ?></div>
        </div>
        <button class="btn-back" type="button" onclick="goBack()">
            <i class="fa fa-arrow-left"></i> <?php echo xlt('Back'); ?>
        </button>
    </div>

    <?php if (!$pid || empty($patient)) : ?>
        <div class="card" style="margin-top:22px; padding:18px;">
            <div class="msg err" style="display:block;">
                <?php echo xlt('No patient selected. Open this screen from Finder Backdate button, or pass ?pid=123 in the URL.'); ?>
            </div>
        </div>
    <?php else: ?>
       <?php
            $fullName = trim(($patient['fname'] ?? '') . ' ' . ($patient['mname'] ?? '') . ' ' . ($patient['lname'] ?? ''));
            $dob = $patient['DOB'] ?? '';
            $sex = $patient['sex'] ?? '';
            $cell = $patient['phone_cell'] ?? '';
        ?>


      <div class="card patient-bar">
    <div class="patient-name">
        <?php echo text($fullName); ?>
    </div>

    <div class="patient-info">
        <span class="label"><?php echo xlt('Mobile'); ?>:</span>
        <span class="value"><?php echo text($cell); ?></span>
    </div>

    <div class="patient-info">
        <span class="label"><?php echo xlt('DOB'); ?>:</span>
        <span class="value"><?php echo text($dob); ?></span>
    </div>

    <div class="patient-info">
        <span class="label"><?php echo xlt('Gender'); ?>:</span>
        <span class="value"><?php echo text($sex); ?></span>
    </div>
</div>


        <div class="card search-card">
            <div class="search-wrap">
                <i class="fa fa-search"></i>
                <input id="inventory_search" class="search-input" type="text"
                       placeholder="<?php echo xla('Search Medicine, Products, Office, etc'); ?>" autocomplete="off" />
            </div>

            <div id="search_results" class="dropdown-results"></div>
        </div>

        <div class="card summary-card">
            <div class="summary-title"><?php echo xlt('Order Summary'); ?></div>

            <div class="top-controls">
                <div class="date-block">
                    <label for="backdate"><?php echo xlt('Backdate'); ?></label>
                    <input type="date" id="backdate" />
                </div>

                <button id="save_btn" class="btn-save" type="button" onclick="saveBackdatedEntry()" disabled>
                    <i class="fa fa-save"></i> <?php echo xlt('Save Backdated Entry'); ?>
                </button>
            </div>

            <div id="msg_ok" class="msg ok"></div>
            <div id="msg_err" class="msg err"></div>

            <div style="margin-top:14px;">
                <table>
                    <thead>
                    <tr>
                        <th><?php echo xlt('PRODUCT NAME'); ?></th>
                        <th><?php echo xlt('LOT NO'); ?></th>
                        <th><?php echo xlt('QUANTITY'); ?></th>
                        <th><?php echo xlt('DISPENSE'); ?></th>
                        <th><?php echo xlt('ADMINISTER'); ?></th>
                    </tr>
                    </thead>
                    <tbody id="order_body">
                        <tr id="empty_row">
                            <td class="empty-row" colspan="5"><?php echo xlt('No items added yet.'); ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    <?php endif; ?>
</div>

<script>
const PID = <?php echo (int)$pid; ?>;
const CSRF = <?php echo js_escape($csrf); ?>;
const WEBROOT = <?php echo js_escape($GLOBALS['webroot']); ?>;

let orderItems = []; // {key, drug_id, lot_number, name, quantity, dispense, administer}

function goBack() {
    // same tab navigation (not a new window)
    window.history.back();
}

// default backdate = today
(function initDate() {
    const el = document.getElementById('backdate');
    if (!el) return;
    const today = new Date();
    const yyyy = today.getFullYear();
    const mm = String(today.getMonth() + 1).padStart(2,'0');
    const dd = String(today.getDate()).padStart(2,'0');
    el.value = `${yyyy}-${mm}-${dd}`;
})();

function showOk(msg) {
    const ok = document.getElementById('msg_ok');
    const er = document.getElementById('msg_err');
    if (er) er.style.display = 'none';
    if (ok) { ok.textContent = msg; ok.style.display = 'block'; }
}
function showErr(msg) {
    const ok = document.getElementById('msg_ok');
    const er = document.getElementById('msg_err');
    if (ok) ok.style.display = 'none';
    if (er) { er.textContent = msg; er.style.display = 'block'; }
}

function setSaveEnabled() {
    const btn = document.getElementById('save_btn');
    if (!btn) return;
    btn.disabled = !(orderItems.length > 0 && PID > 0);
}

function renderOrderTable() {
    const body = document.getElementById('order_body');
    const empty = document.getElementById('empty_row');
    if (!body) return;

    // clear rows except empty
    body.querySelectorAll('tr.data-row').forEach(r => r.remove());

    if (orderItems.length === 0) {
        if (empty) empty.style.display = '';
        setSaveEnabled();
        return;
    }
    if (empty) empty.style.display = 'none';

    orderItems.forEach((it, idx) => {
        const tr = document.createElement('tr');
        tr.className = 'data-row';

        const tdName = document.createElement('td');
        tdName.textContent = it.name;

        const tdLot = document.createElement('td');
        tdLot.textContent = it.lot_number || '';

        const tdQty = document.createElement('td');
        tdQty.innerHTML = `<input class="qty-input" type="number" min="0" value="${it.quantity}" data-idx="${idx}" data-field="quantity">`;

        const tdDisp = document.createElement('td');
        tdDisp.innerHTML = `<input class="qty-input" type="number" min="0" value="${it.dispense}" data-idx="${idx}" data-field="dispense">`;

        const tdAdm = document.createElement('td');
        tdAdm.innerHTML = `<input class="qty-input" type="number" min="0" value="${it.administer}" data-idx="${idx}" data-field="administer">`;

        tr.appendChild(tdName);
        tr.appendChild(tdLot);
        tr.appendChild(tdQty);
        tr.appendChild(tdDisp);
        tr.appendChild(tdAdm);

        body.appendChild(tr);
    });

    setSaveEnabled();
}

document.addEventListener('input', function(e) {
    const t = e.target;
    if (!t || !t.matches('input.qty-input')) return;

    const idx = parseInt(t.getAttribute('data-idx'), 10);
    const field = t.getAttribute('data-field');
    if (isNaN(idx) || !field || !orderItems[idx]) return;

    let val = parseInt(t.value, 10);
    if (isNaN(val) || val < 0) val = 0;

    orderItems[idx][field] = val;

    // optional sanity: keep dispense+administer <= quantity by auto-bumping quantity
    const q = orderItems[idx].quantity || 0;
    const d = orderItems[idx].dispense || 0;
    const a = orderItems[idx].administer || 0;
    if ((d + a) > q) {
        orderItems[idx].quantity = d + a;
        renderOrderTable();
    }

    setSaveEnabled();
});

// ------------------- Inventory Search (simple_search.php) -------------------
let searchTimer = null;

document.getElementById('inventory_search')?.addEventListener('input', function() {
    clearTimeout(searchTimer);
    const q = this.value.trim();
    searchTimer = setTimeout(() => runInventorySearch(q), 220);
});

document.addEventListener('click', function(e) {
    const res = document.getElementById('search_results');
    const box = document.getElementById('inventory_search');
    if (!res || !box) return;
    if (res.contains(e.target) || box.contains(e.target)) return;
    res.style.display = 'none';
});

async function runInventorySearch(query) {
    const resBox = document.getElementById('search_results');
    if (!resBox) return;

    if (!query || query.length < 2) {
        resBox.style.display = 'none';
        resBox.innerHTML = '';
        return;
    }

    try {
        // IMPORTANT: this is what your original POS uses
        const url = `${WEBROOT}/interface/pos/simple_search.php?search=${encodeURIComponent(query)}&limit=20`;
        const r = await fetch(url, { credentials:'same-origin' });
        const data = await r.json();

        const results = (data && data.results) ? data.results : [];
        if (!results.length) {
            resBox.innerHTML = `<div class="dropdown-itemx"><div class="item-sub">No matches</div></div>`;
            resBox.style.display = 'block';
            return;
        }

        resBox.innerHTML = results.map(item => {
    const title = (item.display_name || item.name || '').toString();
    const sub   = (item.lot_display || item.category_name || item.manufacturer || '').toString();

    // Detect "No Lot" based on your returned id OR lot fields
    const idStr = (item.id || '').toString();
    const noLot =
        idStr.includes('_no_lot') ||
        (item.lot_number && item.lot_number === 'No Lot') ||
        (item.lot_display && item.lot_display.toString().toLowerCase().includes('no lot'));

    // Optional: also disable if qoh is 0 (keep/remove depending on your rule)
    const noQty = (item.qoh !== undefined && item.qoh !== null && Number(item.qoh) <= 0);

    const disabled = noLot || noQty;

    const safeTitle = escapeHtml(title);
    const safeSub   = escapeHtml(sub);

    const payload = encodeURIComponent(JSON.stringify(item));

    return `
      <div class="dropdown-itemx ${disabled ? 'disabled' : ''}" data-payload="${payload}">
        <div class="item-title">
          ${safeTitle}
          ${disabled ? `<span class="nolot-badge">No Lot</span>` : ``}
        </div>
        <div class="item-sub">${safeSub}</div>
      </div>
    `;
}).join('');


        resBox.style.display = 'block';

    } catch (err) {
        console.error(err);
        resBox.innerHTML = `<div class="dropdown-itemx"><div class="item-sub">Search error</div></div>`;
        resBox.style.display = 'block';
    }
}

document.getElementById('search_results')?.addEventListener('click', function(e) {
    const row = e.target.closest('.dropdown-itemx');
    if (!row) return;

    const payload = row.getAttribute('data-payload');
    if (!payload) return;

    const item = JSON.parse(decodeURIComponent(payload));

    // We expect drug-type IDs like: drug_148_lot_100 or drug_150_no_lot
    // This is exactly like your returned JSON.
    const parsed = parseDrugId(item.id || '');
    if (!parsed) {
        showErr('Could not parse selected item id.');
        return;
    }

    const key = `${parsed.drug_id}::${parsed.lot_number}`;
    const exists = orderItems.find(x => x.key === key);
    if (exists) {
        // bump quantity
        exists.quantity = (exists.quantity || 0) + 1;
        // default dispense=quantity if you want; for now keep as-is
        renderOrderTable();
    } else {
        orderItems.push({
            key,
            drug_id: parsed.drug_id,
            lot_number: parsed.lot_number,
            name: (item.display_name || item.name || 'Item'),
            quantity: 1,
            dispense: 1,
            administer: 0
        });
        renderOrderTable();
    }

    // clear search + hide results
    const box = document.getElementById('inventory_search');
    const resBox = document.getElementById('search_results');
    if (box) box.value = '';
    if (resBox) { resBox.style.display = 'none'; resBox.innerHTML = ''; }
});

function parseDrugId(id) {
    // Examples:
    // drug_148_lot_100
    // drug_150_no_lot
    const s = (id || '').toString();
    if (!s.startsWith('drug_')) return null;

    // drug_(drugid)_lot_(lot) OR drug_(drugid)_no_lot
    const lotMatch = s.match(/^drug_(\d+)_lot_(.+)$/);
    if (lotMatch) {
        return { drug_id: parseInt(lotMatch[1], 10), lot_number: lotMatch[2] };
    }
    const noLotMatch = s.match(/^drug_(\d+)_no_lot$/);
    if (noLotMatch) {
        return { drug_id: parseInt(noLotMatch[1], 10), lot_number: 'No Lot' };
    }
    return null;
}

function escapeHtml(str) {
    return (str || '').toString()
        .replaceAll('&','&amp;')
        .replaceAll('<','&lt;')
        .replaceAll('>','&gt;')
        .replaceAll('"','&quot;')
        .replaceAll("'","&#039;");
}
function showReceiptToast(message, ms = 3500) {
  let el = document.getElementById('receipt-toast');
  if (!el) {
    el = document.createElement('div');
    el.id = 'receipt-toast';
    el.style.cssText = `
      position: fixed; top: 20px; right: 20px; z-index: 999999;
      background: #28a745; color: #fff; padding: 12px 16px;
      border-radius: 10px; box-shadow: 0 10px 30px rgba(0,0,0,.15);
      font-weight: 600; max-width: 520px; white-space: pre-line;
      opacity: 0; transform: translateY(-6px); transition: all .18s ease;
    `;
    document.body.appendChild(el);
  }

  el.textContent = message;
  el.style.opacity = '1';
  el.style.transform = 'translateY(0)';

  clearTimeout(el._t);
  el._t = setTimeout(() => {
    el.style.opacity = '0';
    el.style.transform = 'translateY(-6px)';
  }, ms);
}
// ------------------- Save to DB -------------------
async function saveBackdatedEntry() 
{
    if (!PID) { showErr('Missing patient id.'); return; }
    if (!orderItems.length) { showErr('No items to save.'); return; }

    const dateEl = document.getElementById('backdate');
    const backdate = dateEl ? dateEl.value : '';
    if (!backdate) { showErr('Please select a backdate.'); return; }
    for (let item of orderItems) {
        if (!item.lot_number || item.lot_number === 'No Lot') {
            alert('No Lot for this inventory. It cannot be backdated.');
            return;
        }
    }

    // Build payload for server
    const payload = {
        pid: PID,
        backdate: backdate,  // YYYY-MM-DD
        items: orderItems.map(it => ({
            drug_id: it.drug_id,
            lot_number: it.lot_number,
            quantity: parseInt(it.quantity || 0, 10),
            dispense: parseInt(it.dispense || 0, 10),
            administer: parseInt(it.administer || 0, 10),
            name: it.name
        })),
        csrf_token_form: CSRF
    };

    try {
        const url = `${WEBROOT}/interface/pos/backdate_save.php`;
        const r = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        const text = await r.text();
let data = null;
try {
  data = JSON.parse(text);
} catch (e) {
  console.error('Server returned non-JSON:', text);
  showErr('Save failed. Server returned HTML/PHP error. Check backdate_save.php.');
  return;
}


        if (!r.ok || !data || !data.success) {
            showErr((data && data.error) ? data.error : 'Save failed.');
            return;
        }

      const receipt = data.receipt_number || 'N/A';
showOk('Saved. Receipt: ' + receipt);
showReceiptToast(`Saved!\nReceipt: ${receipt}`);

        // OPTIONAL: if you want to jump to original POS Dispense Tracking immediately:
        //window.location.href = `${WEBROOT}/interface/pos/pos_modal.php?pid=${PID}&dispense_tracking=1`;

    } catch (err) {
        console.error(err);
        showErr('Save error: ' + err.message);
    }
}

renderOrderTable();

</script>
</body>
</html>
