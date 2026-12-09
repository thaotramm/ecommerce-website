<?php
// Cần biến $addrVals = ['province_id' => int, 'ward_id' => int, 'street' => string]
// và $addrRequired (bool) trước khi include.
$provinces = get_provinces();
$wardsList = $addrVals['province_id'] ? get_wards($addrVals['province_id']) : [];
$req = !empty($addrRequired) ? 'required' : '';
?>
<label>Tỉnh / Thành phố
    <select name="province_id" id="province" <?= $req ?>>
        <option value="">-- Chọn tỉnh / thành phố --</option>
        <?php foreach ($provinces as $pv): ?>
            <option value="<?= $pv['id'] ?>" <?= $addrVals['province_id'] == $pv['id'] ? 'selected' : '' ?>><?= e($pv['full_name']) ?></option>
        <?php endforeach; ?>
    </select>
</label>
<label>Xã / Phường
    <select name="ward_id" id="ward" <?= $req ?>>
        <option value=""><?= $addrVals['province_id'] ? '-- Chọn xã / phường --' : '-- Chọn tỉnh / thành phố trước --' ?></option>
        <?php foreach ($wardsList as $w): ?>
            <option value="<?= $w['id'] ?>" <?= $addrVals['ward_id'] == $w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option>
        <?php endforeach; ?>
    </select>
</label>
<label>Số nhà, tên đường
    <input type="text" name="street" maxlength="150" value="<?= e($addrVals['street']) ?>" placeholder="Ví dụ: 12 Lê Lợi" <?= $req ?>>
</label>
<script>
(function () {
    const province = document.getElementById('province');
    const ward = document.getElementById('ward');
    province.addEventListener('change', async () => {
        ward.innerHTML = '<option value="">Đang tải...</option>';
        if (!province.value) {
            ward.innerHTML = '<option value="">-- Chọn tỉnh / thành phố trước --</option>';
            return;
        }
        try {
            const res = await fetch('locations.php?province_id=' + encodeURIComponent(province.value));
            const list = await res.json();
            ward.innerHTML = '<option value="">-- Chọn xã / phường --</option>';
            list.forEach(w => ward.add(new Option(w.name, w.id)));
        } catch (e) {
            ward.innerHTML = '<option value="">Không tải được danh sách, thử lại</option>';
        }
    });
})();
</script>
