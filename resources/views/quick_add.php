<?php
// Hộp thoại chọn phân loại (màu / kích cỡ) trước khi thêm vào giỏ. Cần $quick (xem build_quick_add_data) và $quickBack.
?>
<?php if ($quick): ?>
<style>
    .qa { position:fixed; inset:0; z-index:9998; display:none; align-items:center; justify-content:center; background:rgba(15,23,42,.55); padding:16px; }
    .qa.open { display:flex; }
    .qa-box { background:#fff; border-radius:14px; width:100%; max-width:640px; max-height:92vh; overflow:auto; box-shadow:0 20px 50px rgba(0,0,0,.3); position:relative; }
    .qa-close { position:absolute; top:10px; right:12px; border:0; background:none; font-size:26px; line-height:1; cursor:pointer; color:#64748b; }
    .qa-body { display:grid; grid-template-columns:200px 1fr; gap:18px; padding:22px; }
    .qa-img { width:200px; height:200px; display:flex; align-items:center; justify-content:center; border:1px solid #f1f5f9; border-radius:10px; background:#fff; }
    .qa-img img { max-width:100%; max-height:100%; object-fit:contain; }
    .qa-name { font-size:16px; font-weight:700; margin:0 28px 6px 0; color:#1e293b; }
    .qa-price { color:#ef4444; font-size:20px; font-weight:700; margin:0 0 8px; }
    .qa .vopt { margin:10px 0 2px; }
    .qa .vopt-label { font-size:13px; color:#475569; margin-bottom:6px; }
    .qa .vopt-label strong { color:#ef4444; }
    .qa .vopt-list { display:flex; flex-wrap:wrap; gap:8px; }
    .qa .vchip { min-width:40px; padding:6px 12px; border:1.5px solid #e2e8f0; border-radius:8px; background:#fff; color:#1e293b; font-size:13px; cursor:pointer; font-family:inherit; display:inline-flex; align-items:center; gap:6px; }
    .qa .vchip:hover:not(:disabled) { border-color:#ef4444; }
    .qa .vchip.active { border-color:#ef4444; background:#fff5f5; color:#ef4444; font-weight:700; }
    .qa .vchip:disabled { opacity:.4; cursor:not-allowed; text-decoration:line-through; background:#f8fafc; }
    .qa .vchip img { width:24px; height:24px; object-fit:contain; border-radius:4px; }
    .qa-qty { display:flex; align-items:center; gap:10px; margin:14px 0 4px; font-size:13px; color:#475569; }
    .qa-qty input { width:80px; padding:6px 8px; border:1px solid #d1d5db; border-radius:6px; font-size:14px; }
    .qa-hint { font-size:12px; color:#dc2626; min-height:18px; margin:6px 0 0; }
    .qa-foot { display:flex; justify-content:flex-end; gap:10px; padding:0 22px 20px; }
    .qa-foot button { padding:10px 22px; border-radius:8px; font-size:14px; font-weight:600; cursor:pointer; border:1px solid #e2e8f0; background:#fff; color:#334155; font-family:inherit; }
    .qa-foot .qa-ok { background:#ef4444; border-color:#ef4444; color:#fff; }
    .qa-foot .qa-ok:disabled { opacity:.5; cursor:not-allowed; }
    @media (max-width:560px) { .qa-body { grid-template-columns:1fr; } .qa-img { width:100%; height:200px; } }
</style>
<div class="qa" id="qa" role="dialog" aria-modal="true" aria-label="Chọn phân loại sản phẩm">
    <form class="qa-box" id="qaForm" method="post" action="cart_action.php">
        <?= shop_csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <input type="hidden" name="product_id" id="qaPid" value="0">
        <input type="hidden" name="variant_id" id="qaVid" value="0">
        <input type="hidden" name="image_id" id="qaImgId" value="0">
        <input type="hidden" name="back" value="<?= e($quickBack) ?>">
        <button type="button" class="qa-close" id="qaClose" aria-label="Đóng">&times;</button>
        <div class="qa-body">
            <div class="qa-img"><img id="qaImg" src="" alt=""></div>
            <div>
                <h3 class="qa-name" id="qaName"></h3>
                <p class="qa-price" id="qaPrice"></p>
                <div class="vopt" id="qaColorWrap"><div class="vopt-label">Màu: <strong id="qaColorText">Chưa chọn</strong></div><div class="vopt-list" id="qaColors"></div></div>
                <div class="vopt" id="qaSizeWrap"><div class="vopt-label">Kích cỡ: <strong id="qaSizeText">Chưa chọn</strong></div><div class="vopt-list" id="qaSizes"></div></div>
                <div class="qa-qty"><label for="qaQty">Số lượng</label><input type="number" name="qty" id="qaQty" value="1" min="1"><span id="qaStock"></span></div>
                <p class="qa-hint" id="qaHint"></p>
            </div>
        </div>
        <div class="qa-foot"><button type="button" id="qaCancel">Hủy</button><button type="submit" class="qa-ok" id="qaOk" disabled>Xác nhận</button></div>
    </form>
</div>
<script>
(function () {
    const QUICK = <?= json_encode($quick, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const $ = id => document.getElementById(id), fmt = n => new Intl.NumberFormat('vi-VN').format(Math.round(n)) + ' đ';
    const qa = $('qa');
    let D = null, colors = [], sizes = [], selColor = '', selSize = '';
    const priceOf = v => (v.price !== null && v.price !== undefined) ? v.price : D.base;
    const imgOf = c => (D.images.find(i => i.color !== '' && i.color.toLowerCase() === c.toLowerCase()) || {}).url || '';
    const inStock = (c, z) => D.variants.some(v => (c === null || v.color === c) && (z === null || v.size === z) && v.stock > 0);
    const current = () => {
        if (colors.length && !selColor) return null;
        if (sizes.length && !selSize) return null;
        return D.variants.find(v => (!colors.length || v.color === selColor) && (!sizes.length || v.size === selSize)) || null;
    };
    function chip(label, active, disabled, fn, img) {
        const b = document.createElement('button'); b.type = 'button'; b.className = 'vchip' + (active ? ' active' : ''); b.disabled = disabled;
        if (img) { const i = document.createElement('img'); i.src = img; i.alt = ''; b.appendChild(i); }
        b.appendChild(document.createTextNode(label)); b.addEventListener('click', fn); return b;
    }
    function render() {
        $('qaColorWrap').style.display = colors.length ? '' : 'none';
        $('qaSizeWrap').style.display = sizes.length ? '' : 'none';
        const cl = $('qaColors'), sl = $('qaSizes'); cl.innerHTML = ''; sl.innerHTML = '';
        colors.forEach(c => cl.appendChild(chip(c, c === selColor, !inStock(c, null), () => {
            selColor = (c === selColor) ? '' : c;
            if (selColor && selSize && !D.variants.some(v => v.color === selColor && v.size === selSize && v.stock > 0)) selSize = '';
            render();
        }, imgOf(c))));
        sizes.forEach(z => sl.appendChild(chip(z, z === selSize, !inStock(selColor || null, z), () => { selSize = (z === selSize) ? '' : z; render(); })));
        $('qaColorText').textContent = selColor || 'Chưa chọn'; $('qaSizeText').textContent = selSize || 'Chưa chọn';
        // Ảnh đổi theo màu đã chọn
        const ci = selColor ? imgOf(selColor) : '';
        $('qaImg').src = ci || (D.images[0] ? D.images[0].url : '');
        const v = current(), qty = $('qaQty'), ok = !!v && v.stock > 0;
        const pool = D.variants.filter(x => (!selColor || x.color === selColor) && (!selSize || x.size === selSize));
        const pr = (pool.length ? pool : D.variants).map(priceOf), lo = Math.min(...pr), hi = Math.max(...pr);
        $('qaPrice').textContent = v ? fmt(priceOf(v)) : (lo === hi ? fmt(lo) : fmt(lo) + ' – ' + fmt(hi));
        $('qaVid').value = v ? v.id : 0;
        $('qaStock').textContent = v ? 'Còn ' + v.stock + ' sản phẩm' : '';
        if (v) { qty.max = Math.max(1, v.stock); if (parseInt(qty.value, 10) > v.stock) qty.value = Math.max(1, v.stock); }
        $('qaOk').disabled = !ok;
        const need = colors.length && sizes.length ? 'màu và kích cỡ' : (sizes.length ? 'kích cỡ' : 'màu');
        $('qaHint').textContent = ok ? '' : (v ? 'Phân loại này đã hết hàng.' : 'Vui lòng chọn ' + need + ' rồi bấm Xác nhận.');
    }
    function open(pid) {
        D = QUICK[pid]; if (!D) return;
        colors = [...new Set(D.variants.map(v => v.color).filter(c => c !== ''))];
        sizes  = [...new Set(D.variants.map(v => v.size).filter(c => c !== ''))];
        selColor = colors.length === 1 ? colors[0] : ''; selSize = sizes.length === 1 ? sizes[0] : '';
        $('qaPid').value = pid; $('qaName').textContent = D.name; $('qaQty').value = 1;
        render(); qa.classList.add('open'); document.body.style.overflow = 'hidden';
    }
    function close() { qa.classList.remove('open'); document.body.style.overflow = ''; }
    document.querySelectorAll('[data-quick]').forEach(b => b.addEventListener('click', () => open(b.dataset.quick)));
    $('qaClose').addEventListener('click', close); $('qaCancel').addEventListener('click', close);
    qa.addEventListener('click', e => { if (e.target === qa) close(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && qa.classList.contains('open')) close(); });
    $('qaForm').addEventListener('submit', e => { const v = current(); if (!v || v.stock <= 0) e.preventDefault(); });
})();
</script>
<?php endif; ?>
