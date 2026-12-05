<?php

declare(strict_types=1);

$basePath = '../../';
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/Services/DrrmReliefGoodsAuthorizationService.php';
require_once __DIR__ . '/../../src/Services/DrrmReliefGoodsCsrfService.php';

$authorization = \App\Services\DrrmReliefGoodsAuthorizationService::fromTrustedSession($headerUser);
if (!$authorization->canView()) {
    header('Location: ../dashboard.php');
    exit;
}
$canCreate = $authorization->canCreate();
$csrfToken = $canCreate ? (new \App\Services\DrrmReliefGoodsCsrfService())->token() : null;
include '../../includes/header.php';
include '../../includes/sidebar.php';
?>
<link rel="stylesheet" href="<?php echo $basePath; ?>assets/css/drrm/relief-goods.css?v=<?php echo rawurlencode((string) filemtime(__DIR__ . '/../../assets/css/drrm/relief-goods.css')); ?>">
<main class="flex-1 min-w-0 w-full overflow-y-auto p-4 sm:p-6 md:p-8">
  <section class="mx-auto w-full max-w-[1600px] space-y-6" aria-labelledby="reliefTitle">
    <header class="flex flex-col gap-4 border-b border-slate-200/70 pb-5 lg:flex-row lg:items-start lg:justify-between">
      <div>
        <p class="text-[10px] font-black uppercase tracking-[0.18em] text-brand-dark">Disaster Risk Reduction &amp; Management</p>
        <h1 id="reliefTitle" class="mt-1 text-xl font-black tracking-tight text-slate-900 sm:text-2xl">Relief Goods Distribution Tracker</h1>
        <p class="mt-1 max-w-3xl text-xs font-medium leading-relaxed text-slate-500">Track relief inventory, receive goods, and release supplies to verified response destinations.</p>
      </div>
      <?php if ($canCreate): ?><span class="inline-flex h-fit items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2 text-[10px] font-black uppercase tracking-wider text-emerald-700"><i class="fa-solid fa-lock-open" aria-hidden="true"></i>Operations enabled</span><?php endif; ?>
    </header>
    <p id="reliefStatus" class="text-xs font-bold text-slate-500" role="status" aria-live="polite">Loading relief records...</p>
    <section class="grid grid-cols-1 gap-3 sm:grid-cols-3" aria-label="Relief inventory summary">
      <?php foreach (['total_items' => 'Relief Items', 'available_items' => 'Items In Stock', 'low_stock_items' => 'Low Stock Items'] as $key => $label): ?>
        <article class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs"><p class="text-[9px] font-black uppercase tracking-wider text-slate-400"><?php echo $label; ?></p><p id="summary-<?php echo $key; ?>" class="mt-2 text-2xl font-black text-slate-800">0</p></article>
      <?php endforeach; ?>
    </section>
    <div class="grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1.2fr)_minmax(340px,1fr)]">
      <section class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs" aria-labelledby="inventoryTitle">
        <div class="flex items-center justify-between gap-3"><h2 id="inventoryTitle" class="text-sm font-black text-slate-800">Current Inventory</h2><button type="button" id="refreshRelief" class="relief-secondary-button rounded-lg border border-slate-200 px-3 py-2 text-[10px] font-black uppercase tracking-wider text-slate-600"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Refresh</button></div>
        <div class="mt-4 overflow-x-auto"><table class="w-full min-w-[720px] text-left text-[11px]"><thead class="border-b border-slate-100 text-[9px] font-black uppercase tracking-wider text-slate-400"><tr><th class="px-2 py-3">Item</th><th class="px-2 py-3">Category</th><th class="px-2 py-3">Unit</th><th class="px-2 py-3 text-right">Available</th><th class="px-2 py-3 text-right">Minimum Stock Level</th><th class="px-2 py-3">Status</th></tr></thead><tbody id="inventoryBody" class="divide-y divide-slate-100"></tbody></table></div>
      </section>
      <?php if ($canCreate): ?>
        <div class="space-y-4">
          <section class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs"><h2 class="text-sm font-black text-slate-800">Receive Goods</h2><form id="receiveForm" class="mt-4 space-y-3"><select name="item_id" required class="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"><option value="">Select relief item</option></select><input name="quantity" type="number" min="0.001" step="0.001" required placeholder="Quantity received" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"><input name="source" maxlength="180" placeholder="Source / donor (optional)" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"><input name="reference_note" maxlength="500" placeholder="Reference or notes (optional)" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"><button class="relief-action-button w-full rounded-lg bg-slate-900 px-3 py-2.5 text-[10px] font-black uppercase tracking-wider text-white" type="submit"><i class="fa-solid fa-boxes-stacked" aria-hidden="true"></i> Receive stock</button></form></section>
          <section class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs">
            <h2 class="text-sm font-black text-slate-800">Release Distribution</h2>
            <form id="distributionForm" class="mt-4 space-y-3">
              <select name="destination_type" aria-label="Destination type" required class="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"><option value="">Destination type</option><option value="BARANGAY">Barangay</option><option value="EVACUATION_CENTER">Evacuation Center</option></select>
              <select name="destination_id" aria-label="Destination" required class="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"><option value="">Destination</option></select>
              <label class="block text-xs font-bold text-slate-600">Street or distribution site (optional)
                <input name="location" maxlength="240" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-xs font-normal">
              </label>
              <div id="distributionItems" class="space-y-2"></div>
              <button type="button" id="addDistributionItem" class="relief-secondary-button w-full rounded-lg border border-dashed border-slate-300 px-3 py-2 text-[10px] font-black uppercase tracking-wider text-slate-600"><i class="fa-solid fa-plus" aria-hidden="true"></i> Add item</button>
              <textarea name="notes" aria-label="Notes" maxlength="2000" rows="2" placeholder="Notes (optional)" class="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"></textarea>
              <button class="relief-action-button w-full rounded-lg bg-brand-dark px-3 py-2.5 text-[10px] font-black uppercase tracking-wider text-white" type="submit"><i class="fa-solid fa-truck-fast" aria-hidden="true"></i> Release goods</button>
            </form>
          </section>
        </div>
      <?php endif; ?>
    </div>
    <section class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs" aria-labelledby="distributionHistoryTitle">
      <h2 id="distributionHistoryTitle" class="text-sm font-black text-slate-800">Distribution Records</h2>
      <p class="mt-1 text-xs text-slate-500">Dates and times use Asia/Manila. The item filter finds distributions containing that item. Each record shows the full release.</p>
      <form id="distributionFilters" class="my-4 grid gap-3 text-xs sm:grid-cols-2 xl:grid-cols-6">
        <label class="font-bold text-slate-600">Distribution No.
          <input name="reference" type="search" maxlength="40" placeholder="REL-…" class="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 font-normal">
        </label>
        <label class="font-bold text-slate-600">Barangay
          <select name="barangay_id" class="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 font-normal"><option value="">All barangays</option></select>
        </label>
        <label class="font-bold text-slate-600">Status
          <select name="status" class="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 font-normal"><option value="">All statuses</option><option value="PREPARED">Prepared</option><option value="RELEASED">Released</option><option value="RECEIVED">Received</option><option value="CANCELLED">Cancelled</option></select>
        </label>
        <label class="font-bold text-slate-600">Relief Item
          <select name="relief_item_id" class="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 font-normal"><option value="">All relief items</option></select>
        </label>
        <label class="font-bold text-slate-600">Distribution Date From
          <input name="date_from" type="date" class="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 font-normal">
        </label>
        <label class="font-bold text-slate-600">Distribution Date To
          <input name="date_to" type="date" class="mt-1 w-full rounded-lg border border-slate-200 px-2 py-2 font-normal">
        </label>
        <div class="flex gap-2 sm:col-span-2">
          <button type="submit" class="relief-action-button rounded-lg bg-brand-dark px-3 py-2 font-bold text-white">Apply filters</button>
          <button type="reset" class="relief-secondary-button rounded-lg border border-slate-200 px-3 py-2 font-bold text-slate-600">Clear filters</button>
        </div>
      </form>
      <p id="distributionHistoryStatus" class="text-xs font-bold text-slate-500" role="status" aria-live="polite">Loading distribution records…</p>
      <div class="mt-2 overflow-x-auto">
        <table class="w-full min-w-[820px] text-left text-[11px]">
          <thead class="border-b border-slate-100 text-[9px] font-black uppercase tracking-wider text-slate-500">
            <tr><th scope="col" class="px-2 py-3">Distribution No.</th><th scope="col" class="px-2 py-3">Distribution Date / Time</th><th scope="col" class="px-2 py-3">Destination / Location</th><th scope="col" class="px-2 py-3">Item Quantities</th><th scope="col" class="px-2 py-3">Households / Servings</th><th scope="col" class="px-2 py-3">Status</th><th scope="col" class="px-2 py-3">Action</th></tr>
          </thead>
          <tbody id="distributionBody" class="divide-y divide-slate-100"></tbody>
        </table>
      </div>
      <nav aria-label="Distribution record pages" class="mt-3 flex gap-2 text-xs">
        <button id="previousDistributionPage" type="button" disabled class="relief-secondary-button rounded-lg border border-slate-200 px-3 py-2 font-bold text-slate-600 disabled:opacity-50">Previous</button>
        <button id="nextDistributionPage" type="button" disabled class="relief-secondary-button rounded-lg border border-slate-200 px-3 py-2 font-bold text-slate-600 disabled:opacity-50">Next</button>
      </nav>
    </section>
    <dialog id="distributionDetails" aria-labelledby="distributionDetailsTitle" class="m-auto max-h-[90vh] w-11/12 max-w-2xl overflow-y-auto rounded-2xl border border-slate-200 bg-white p-5 shadow-xl backdrop:bg-slate-900/50">
      <div class="flex items-start justify-between gap-3">
        <h2 id="distributionDetailsTitle" class="text-sm font-black text-slate-800">Distribution Details</h2>
        <form method="dialog"><button class="relief-secondary-button rounded-lg border border-slate-200 px-3 py-2 text-xs font-bold text-slate-600">Close</button></form>
      </div>
      <div id="distributionDetailsBody" class="mt-3 space-y-4 text-xs text-slate-700"></div>
      <?php if ($canCreate): ?>
        <form id="distributionReceiptForm" hidden class="mt-5 space-y-3 border-t border-slate-200 pt-4">
          <label class="block text-xs font-bold text-slate-600">Receiving organization or designated representative
            <input name="receiving_entity" maxlength="240" required class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-xs font-normal">
          </label>
          <button type="submit" class="relief-action-button rounded-lg bg-brand-dark px-3 py-2 text-xs font-bold text-white">Confirm receipt</button>
        </form>
      <?php endif; ?>
      <p id="distributionDetailStatus" class="mt-2 text-xs font-bold" role="status" aria-live="polite"></p>
    </dialog>
    <section class="space-y-4" aria-labelledby="beneficiaryTitle">
      <div><h2 id="beneficiaryTitle" class="text-sm font-black text-slate-800">Beneficiary Monitoring</h2><p id="beneficiaryStatus" class="mt-1 text-xs font-bold text-slate-500" role="status" aria-live="polite">Monitoring registered households and assistance.</p></div>
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <?php foreach (['registered_households' => 'Registered Households', 'served_households' => 'Served Households', 'not_yet_served' => 'Not Yet Served', 'people_represented' => 'People Represented'] as $key => $label): ?>
          <article class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs"><p class="text-[9px] font-black uppercase tracking-wider text-slate-400"><?php echo $label; ?></p><p id="beneficiary-summary-<?php echo $key; ?>" class="mt-2 text-2xl font-black text-slate-800">0</p></article>
        <?php endforeach; ?>
      </div>
      <?php if ($canCreate): ?>
        <section class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs"><h3 class="text-sm font-black text-slate-800">Register Beneficiary Household</h3><form id="beneficiaryForm" class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2"><input name="household_head_name" maxlength="180" required placeholder="Household head name" class="rounded-lg border border-slate-200 px-3 py-2 text-xs"><select id="beneficiaryBarangay" name="barangay_id" required class="rounded-lg border border-slate-200 px-3 py-2 text-xs"><option value="">Select barangay</option></select><label class="text-[10px] font-bold text-slate-500">Household Size (Number of People)<input name="household_size" type="number" min="1" max="1000" step="1" required placeholder="Number of household members" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-xs"></label><input name="contact_number" maxlength="40" placeholder="Contact number (optional)" class="rounded-lg border border-slate-200 px-3 py-2 text-xs"><input name="location_notes" maxlength="1000" placeholder="Address / location notes (optional)" class="rounded-lg border border-slate-200 px-3 py-2 text-xs"><input name="registration_notes" maxlength="2000" placeholder="Registration notes (optional)" class="rounded-lg border border-slate-200 px-3 py-2 text-xs"><button class="relief-action-button sm:col-span-2 w-full rounded-lg bg-slate-900 px-3 py-2.5 text-[10px] font-black uppercase tracking-wider text-white" type="submit"><i class="fa-solid fa-user-plus" aria-hidden="true"></i> Register beneficiary</button></form></section>
      <?php endif; ?>
      <section class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs"><h3 class="text-sm font-black text-slate-800">Beneficiary Registry</h3><div class="mt-4 overflow-x-auto"><table class="w-full min-w-[860px] text-left text-[11px]"><thead class="border-b border-slate-100 text-[9px] font-black uppercase tracking-wider text-slate-400"><tr><th class="px-2 py-3">Household Head</th><th class="px-2 py-3">Barangay</th><th class="px-2 py-3">Household Size</th><th class="px-2 py-3">Status</th><th class="px-2 py-3">Last Assistance</th><th class="px-2 py-3">Action</th></tr></thead><tbody id="beneficiaryBody" class="divide-y divide-slate-100"></tbody></table></div></section>
    </section>
  </section>
</main>
<script>window.CiventralReliefGoodsConfig = <?php echo json_encode(['endpoint' => $basePath . 'api/drrm/relief-goods.php', 'csrfToken' => $csrfToken, 'canCreate' => $canCreate], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;</script>
<script src="<?php echo $basePath; ?>assets/js/drrm/relief-goods.js?v=<?php echo rawurlencode((string) filemtime(__DIR__ . '/../../assets/js/drrm/relief-goods.js')); ?>"></script>
