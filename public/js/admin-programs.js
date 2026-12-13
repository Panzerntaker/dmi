        (function () {
            var panel = document.getElementById('programEditorPanel');
            var toggleBtn = document.getElementById('toggleNewProgramBtn');
            var closeBtn = document.getElementById('closeProgramEditorBtn');
            var heading = document.getElementById('programEditorHeading');
            var methodInput = document.getElementById('programFormMethod');
            var modeInput = document.getElementById('programFormMode');
            var submitBtn = document.getElementById('pfSubmitBtn');
            var idWrap = document.getElementById('pfIdWrap');

            var fTitle = document.getElementById('pfTitle');
            var fReg = document.getElementById('pfRegCode');
            var fId = document.getElementById('pfId');
            var fScheme = document.getElementById('pfScheme');
            var fCat = document.getElementById('pfCat');
            var fJp = document.getElementById('pfJp');
            var fFeeUji = document.getElementById('pfFeeUji');
            var fFeeLatih = document.getElementById('pfFeeLatih');
            var fPrice = document.getElementById('pfPrice');
            var fUnit = document.getElementById('pfUnitGroup');
            var fDelivery = document.getElementById('pfDelivery');
            var fBLabel = document.getElementById('pfBatchLabel');
            var fBPlace = document.getElementById('pfBatchPlace');
            var fBSeats = document.getElementById('pfBatchSeats');
            var fBCapacity = document.getElementById('pfBatchCapacity');
            var fAudience = document.getElementById('pfAudience');
            var fOutcome = document.getElementById('pfOutcome');
            var totalPreview = document.getElementById('pfTotalPreview');

            function syncTotal() {
                if (!totalPreview || !fPrice) return;
                var val = Number(fPrice.value || 0);
                totalPreview.textContent = 'Rp ' + val.toLocaleString('id-ID');
            }

            function recalcPrice() {
                var lat = Number(fFeeLatih.value || 0);
                var uji = fScheme.value === 'bnsp' ? Number(fFeeUji.value || 0) : 0;
                fPrice.value = lat + uji;
                syncTotal();
            }

            if (fFeeUji) fFeeUji.addEventListener('input', recalcPrice);
            if (fFeeLatih) fFeeLatih.addEventListener('input', recalcPrice);
            if (fScheme) fScheme.addEventListener('change', recalcPrice);
            if (fPrice) fPrice.addEventListener('input', syncTotal);

            if (fTitle && fId) {
                fTitle.addEventListener('input', function () {
                    if (modeInput.value === 'create' && !fId.dataset.touched) {
                        fId.value = fTitle.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60);
                    }
                });
                fId.addEventListener('input', function () { fId.dataset.touched = '1'; });
            }

            function openCreate() {
                panel.action = panel.getAttribute('data-store-url');
                methodInput.value = 'POST';
                modeInput.value = 'create';
                heading.textContent = 'Tambah Program Baru';
                submitBtn.textContent = 'Simpan Program Baru';
                if (idWrap) idWrap.style.display = 'block';
                fId.required = true;
                fId.disabled = false;
                fId.value = '';
                delete fId.dataset.touched;
                fTitle.value = '';
                fReg.value = 'CL';
                fScheme.value = 'bnsp';
                fCat.value = 'rpl';
                fJp.value = 16;
                fFeeUji.value = 400000;
                fFeeLatih.value = 150000;
                fPrice.value = 550000;
                fUnit.value = 'J.620600';
                fDelivery.value = 'Tatap muka di TUK Bekasi / Zoom';
                fBLabel.value = '14-15 Feb 2027';
                fBPlace.value = 'Lab TUK Bantargebang';
                fBSeats.value = 15;
                if (fBCapacity) fBCapacity.value = '';
                fAudience.value = 'Profesional TI, analis data, dan lulusan Vokasi/S1.';
                fOutcome.value = 'Mampu merancang solusi kerja terstandar SKKNI BNSP.';
                syncTotal();
                panel.style.display = 'block';
                panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }

            if (toggleBtn) {
                toggleBtn.addEventListener('click', function () {
                    if (panel.style.display === 'block' && modeInput.value === 'create') {
                        panel.style.display = 'none';
                    } else {
                        openCreate();
                    }
                });
            }

            if (closeBtn) {
                closeBtn.addEventListener('click', function () {
                    panel.style.display = 'none';
                });
            }

            document.querySelectorAll('[data-edit-program]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var p = JSON.parse(btn.getAttribute('data-edit-program'));
                    panel.action = p.update_url;
                    methodInput.value = 'PATCH';
                    modeInput.value = 'edit';
                    heading.textContent = 'Ubah Program & Batch Terdekat';
                    submitBtn.textContent = 'Simpan Perubahan';
                    if (idWrap) idWrap.style.display = 'none';
                    fId.required = false;
                    fId.disabled = true;
                    fTitle.value = p.title;
                    fReg.value = p.reg_code;
                    fScheme.value = p.scheme;
                    fCat.value = p.cat;
                    fJp.value = p.jp;
                    fFeeUji.value = p.fee_uji;
                    fFeeLatih.value = p.fee_latih;
                    fPrice.value = p.price;
                    fUnit.value = p.unit_group || '';
                    fDelivery.value = p.delivery;
                    fAudience.value = p.audience;
                    fOutcome.value = p.outcome;
                    fBLabel.value = p.batch_label || '';
                    fBPlace.value = p.batch_place || '';
                    fBSeats.value = p.batch_seats;
                    if (fBCapacity) fBCapacity.value = p.batch_capacity == null ? '' : p.batch_capacity;
                    syncTotal();
                    panel.style.display = 'block';
                    panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            });

            syncTotal();
        })();
    
