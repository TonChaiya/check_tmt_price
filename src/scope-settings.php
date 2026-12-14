<?php
try {
    $identity = DataScope::requireFacility($facility ?? ['matches' => false]);
    $scope = DataScope::load($identity);
    $compatibility = Compatibility::inspect($connection);
    $catalog = DataScope::catalog($connection);
    $categories = [];
    foreach ($catalog as $item) {
        $code = DataScope::category($item);
        $categories[$code] = $code === '' ? 'ไม่ระบุหมวดหมู่' : DrugMatcher::typeLabel($code);
    }
    ksort($categories, SORT_STRING);
} catch (Throwable $error) {
    echo '<section class="workspace"><p class="notice notice-error">เปิดการตั้งค่าขอบเขตไม่ได้ กรุณาตรวจการเชื่อมต่อและตั้ง PCUCODE ให้ตรงกับ JHCIS</p></section>';
    return;
}
?>
<section class="workspace">
    <div class="section-heading">
        <h2>ขอบเขตข้อมูล JHCIS</h2>
        <p>ค่าเริ่มต้น 01, 04, 05, 06, 10 เฉพาะรายการมีใช้ และรวมทุกรายการในแต่ละหมวด</p>
    </div>
    <details class="compatibility" open>
        <summary>ความเข้ากันได้ของฐานข้อมูล · <?= $compatibility['issues'] ? 'จำกัดให้อ่านอย่างเดียว' : 'ผ่านเงื่อนไขตรวจอัปเดต' ?></summary>
        <p>Server <?= h($compatibility['version']) ?> · <?= h(implode(' / ', array_map(
            static fn ($table, $engine): string => "$table: $engine", array_keys($compatibility['engines']), $compatibility['engines']
        ))) ?></p>
        <p><?= h(implode(' · ', array_map(static fn ($field, $type): string => "$field $type",
            array_keys($compatibility['capacity']), $compatibility['capacity']))) ?></p>
        <p>Unique key <?= h((string) ($compatibility['unique_key'] ?: 'ยืนยันไม่ได้')) ?> ·
            <?= $compatibility['trigger_visibility'] ? 'อ่าน metadata ของ trigger ได้' : 'ยืนยันสิทธิ์อ่าน trigger ไม่ได้' ?></p>
        <?php if ($compatibility['issues']): ?><p class="notice-error"><?= h(implode(' · ', $compatibility['issues'])) ?></p><?php endif; ?>
        <?php if (($compatibility['engines']['cdrug'] ?? '') === 'MyISAM'): ?><p>MyISAM บันทึกทีละคำสั่งและย้อนกลับด้วย transaction ไม่ได้</p><?php endif; ?>
    </details>
    <form id="scopeForm" method="post">
        <input type="hidden" name="action" value="save_scope">
        <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token']) ?>">
        <input type="hidden" name="scope_identity" value="<?= h($identity) ?>">
        <input type="hidden" name="scope_revision" value="<?= h(scopeHash($scope)) ?>">
        <input type="hidden" name="scope_json">
        <div class="scope-toolbar">
            <label class="check-chip"><input id="scopeAll" type="checkbox"> ทุกหมวดหมู่</label>
            <label>สถานะ
                <select id="scopeStatus">
                    <option value="active">มีใช้</option><option value="inactive">ปิดใช้</option><option value="all">ทุกสถานะ (รวมไม่ระบุ)</option>
                </select>
            </label>
            <button class="ghost-button" type="button" id="scopeDefaults">คืนค่าเริ่มต้น</button>
            <button class="primary-button" type="submit">บันทึกขอบเขต</button>
            <span id="scopeDirty" hidden>ยังไม่ได้บันทึก</span>
        </div>
        <div class="scope-categories">
            <div class="scope-category scope-category-head" aria-hidden="true"><span>รหัส</span><span>หมวดหมู่</span><span>เปิดใช้</span><span>กฎรายการ</span><span>จัดการ</span></div>
            <?php foreach ($categories as $code => $label): ?>
                <div class="scope-category">
                    <code><?= h((string) $code ?: '—') ?></code>
                    <span><?= h(preg_replace('/^\d+ = /', '', $label)) ?></span>
                    <label class="scope-enabled"><input type="checkbox" aria-label="<?= h('เปิดใช้ ' . $label) ?>" data-scope-category="<?= h((string) $code) ?>"></label>
                    <span data-rule-summary="<?= h((string) $code) ?>"></span>
                    <button class="ghost-button small-button" type="button" data-edit-category="<?= h((string) $code) ?>">ตั้งค่ารายการ</button>
                </div>
            <?php endforeach; ?>
        </div>
        <section id="scopeEditor" hidden>
            <div class="scope-toolbar">
                <h3 id="scopeEditorTitle"></h3>
                <label>กฎรายการ
                    <select id="scopeMode"><option value="all">ทุกรายการ</option><option value="include">เฉพาะที่เลือก</option><option value="exclude">ยกเว้นที่เลือก</option></select>
                </label>
                <button class="ghost-button" type="button" id="scopeClose">ปิดรายการ</button>
            </div>
            <div id="scopeSelection" hidden>
                <p id="scopeReview" role="status"></p>
                <div class="scope-toolbar">
                    <input type="search" id="scopeSearch" aria-label="ค้นหารายการ" placeholder="ค้นหารหัสหรือชื่อรายการ">
                    <select id="scopeItemStatus" aria-label="สถานะรายการ"><option value="">ทุกสถานะ</option><option value="1">มีใช้</option><option value="2">ปิดใช้</option></select>
                    <select id="scopeView" aria-label="แสดงรายการ"><option value="all">ทั้งหมด</option><option value="selected">ที่เลือก</option><option value="unselected">ที่ยังไม่เลือก</option></select>
                    <select id="scopeSort" aria-label="เรียงรายการ"><option value="codeAsc">รหัส ↑</option><option value="codeDesc">รหัส ↓</option><option value="nameAsc">ชื่อ ↑</option><option value="nameDesc">ชื่อ ↓</option></select>
                    <select id="scopePageSize" aria-label="จำนวนต่อหน้า"><option>25</option><option>50</option><option>100</option></select>
                    <button class="ghost-button" type="button" id="scopeSelectFiltered">เลือกทั้งหมดที่กรอง</button>
                </div>
                <p id="scopeCounts" aria-live="polite"></p>
                <div class="coverage-table-wrap table-wrap">
                    <table class="coverage-table">
                        <thead><tr><th>เลือก / เอาออก</th><th>รหัส</th><th>ชื่อรายการ</th><th>สถานะ</th></tr></thead>
                        <tbody id="scopeItems"></tbody>
                    </table>
                </div>
                <div class="scope-toolbar">
                    <button class="ghost-button" type="button" id="scopePrevious">ก่อนหน้า</button>
                    <span id="scopePage"></span>
                    <button class="ghost-button" type="button" id="scopeNext">ถัดไป</button>
                </div>
            </div>
        </section>
    </form>
</section>
<script id="scopeData" type="application/json"><?= json_encode(['scope' => $scope, 'catalog' => $catalog,
    'categories' => $categories, 'defaults' => DataScope::defaults()], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script defer src="assets/scope.js?v=<?= (int) filemtime(__DIR__ . '/../assets/scope.js') ?>"></script>
