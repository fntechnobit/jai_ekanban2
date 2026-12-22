/**
 * Halaman Generate Kanban (generate per CO).
 *
 * Semua angka datang dari server (GenerateKanbanPageService); layar ini hanya
 * menampilkan, memfilter, dan mengirim perubahan. Setiap perubahan (qty, tambah
 * assy, reset, generate, batal) disimpan lalu data dimuat ulang, supaya saran
 * CO lain ikut menyesuaikan sisa saldo.
 */
(function ($) {
    'use strict';

    var C = window.GK_CONFIG || {};
    var R = C.routes || {};
    var ADMIN = !!C.isAdmin;

    var D = null;          // data dari server
    var sel = null;        // key tab yang dibuka
    var pick = {};         // baris yang dicentang (hanya di tab yang dibuka)
    var dt = null, dtS = '', dtL = 100;
    var busy = false;
    var tokens = {};       // token permintaan generate per baris+isi, dipakai ulang bila jaringan putus
    var addRow = null;     // baris yang sedang ditambah assy

    var STAT = { ok: 'bg-success', siap: 'bg-info', tam: 'bg-warning text-dark', wait: 'bg-secondary', late: 'bg-danger', baru: 'bg-danger' };

    // ── util ────────────────────────────────────────────────────────────────
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; });
    }
    function f(n) { return Number(n || 0).toLocaleString('id-ID'); }
    function idn(k) { return String(k).replace(/\W/g, '_'); }
    function rk(r) { return r.cv_id + '|' + r.slot.key; }
    function nama(s) { return 'S' + s.shift + ' CO' + s.cutoff; }
    function rakit(r) { return nama(r.slot) + (r.slot.other_day ? ' ' + r.slot.date_short : ''); }
    function belum(r) { return r.qty_pending > 0; }
    function bisaGen(r) { return r.can_generate; }
    // Masih perlu di-generate (siapa pun yang melihat): ada qty dan jam rakitnya belum lewat.
    function perlu(r) { return belum(r) && !r.ended; }
    function tab() { return D ? D.tabs.filter(function (t) { return t.key === sel; })[0] : null; }
    function barisTab(key) { return D.rows.filter(function (r) { return r.tab === key; }); }
    function cariBaris(k) { return D.rows.filter(function (r) { return rk(r) === k; })[0]; }

    function token() {
        if (window.crypto && window.crypto.getRandomValues) {
            var a = new Uint8Array(16);
            window.crypto.getRandomValues(a);
            return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
        }
        return Date.now().toString(36) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
    }

    function say(msg, type) {
        if (typeof showToast === 'function') {
            showToast(type || 'success', msg);
        } else {
            alert(msg);
        }
    }

    function pesanGagal(xhr, awal) {
        var j = (xhr && xhr.responseJSON) || {};
        if (j.errors && !j.errors.code) {
            var e = [];
            $.each(j.errors, function (k, v) { e.push($.isArray(v) ? v.join(' ') : v); });
            if (e.length) return e.join(' ');
        }
        return j.message || (awal || 'Permintaan gagal') + (xhr && xhr.status ? ' (HTTP ' + xhr.status + ')' : '') + '.';
    }

    function cocok(r) {
        var a = $('#gk-area').val(), c = $('#gk-cv').val();
        var s = (dt ? dt.search() : dtS).trim().toLowerCase();
        if (a && r.area !== a) return false;
        if (c && String(r.cv_id) !== String(c)) return false;
        if (!s) return true;
        var teks = [r.cv, r.area].concat(r.generated.map(function (z) { return z.assy; }), r.pending.map(function (z) { return z.assy; }));
        return teks.some(function (t) { return String(t).toLowerCase().indexOf(s) >= 0; });
    }

    function pilihan(rows) {
        return rows.filter(function (r) { return cocok(r) && bisaGen(r) && pick[rk(r)]; });
    }

    function isiTab(rows) {
        var m = {}, urut = [];
        rows.forEach(function (r) {
            if (!m[r.slot.key]) { m[r.slot.key] = { r: r, n: 0 }; urut.push(m[r.slot.key]); }
            m[r.slot.key].n++;
        });
        return urut.sort(function (a, b) { return a.r.slot.start_at < b.r.slot.start_at ? -1 : 1; });
    }

    // ── muat data ───────────────────────────────────────────────────────────
    function load(date, keepTab) {
        return $.get(R.data, date ? { date: date } : {}).done(function (res) {
            var lama = sel;
            D = res.data;
            isiFilter();
            var ada = keepTab && D.tabs.some(function (t) { return t.key === lama; });
            if (ada) {
                sel = lama;
            } else {
                sel = defTab();
                pick = {};
            }
            $('#gk-loading').hide();
            $('#gk-act').prop('hidden', false);
            draw();
        }).fail(function (xhr) {
            $('#gk-loading').html('<span class="text-danger"><i class="fa-solid fa-triangle-exclamation me-1"></i>'
                + esc(pesanGagal(xhr, 'Gagal memuat data')) + '</span>');
        });
    }

    // Tab awal: jadwal print paling awal (sampai sekarang) yang masih punya baris belum generate;
    // selain itu tab yang sedang berjalan, lalu tab pertama yang punya baris belum generate.
    function defTab() {
        var T = D.tabs, i, sampai = [];
        for (i = 0; i < T.length; i++) {
            if (T[i].ended || T[i].now) sampai.push(T[i]);
        }
        var ada = function (t) { return barisTab(t.key).some(perlu); };
        var l = sampai.filter(ada)[0];
        if (l) return l.key;
        var n = T.filter(function (t) { return t.now; })[0];
        if (n) return n.key;
        l = T.filter(ada)[0];
        if (l) return l.key;
        return (T.filter(function (t) { return t.key !== 'awal'; })[0] || T[0]).key;
    }

    // ── filter ──────────────────────────────────────────────────────────────
    var filterSiap = false;
    function isiFilter() {
        var $t = $('#gk-tgl');
        $t.html(D.dates.map(function (d) {
            return '<option value="' + esc(d.value) + '"' + (d.value === D.date ? ' selected' : '') + '>' + esc(d.label) + '</option>';
        }).join(''));
        $t.trigger('change.select2');

        var a = $('#gk-area').val();
        $('#gk-area').html('<option value=""></option>' + D.areas.map(function (x) {
            return '<option value="' + esc(x) + '">' + esc(x) + '</option>';
        }).join(''));
        $('#gk-area').val(D.areas.indexOf(a) >= 0 ? a : '').trigger('change.select2');
        opsiCV();

        if (!filterSiap && $.fn.select2) {
            filterSiap = true;
            $t.select2({ theme: 'bootstrap-5', minimumResultsForSearch: Infinity }).on('change', function () {
                if (D && $t.val() !== D.date) load($t.val(), false);
            });
            $('#gk-area').select2({ theme: 'bootstrap-5', allowClear: true, placeholder: '- All Area -' }).on('change', function () {
                opsiCV();
                draw();
            });
            $('#gk-cv').select2({ theme: 'bootstrap-5', allowClear: true, placeholder: '- All Conveyor -' }).on('change', pilihCV);
        }
    }

    function opsiCV() {
        var a = $('#gk-area').val(), c = $('#gk-cv').val();
        var L = D.conveyors.filter(function (x) { return !a || x.area === a; });
        var G = [];
        L.forEach(function (x) { if (G.indexOf(x.area) < 0) G.push(x.area); });
        $('#gk-cv').html('<option value=""></option>' + G.map(function (g) {
            return '<optgroup label="' + esc(g) + '">' + L.filter(function (x) { return x.area === g; }).map(function (x) {
                return '<option value="' + x.id + '">' + esc(x.name) + '</option>';
            }).join('') + '</optgroup>';
        }).join(''));
        $('#gk-cv').val(L.some(function (x) { return String(x.id) === String(c); }) ? c : '').trigger('change.select2');
    }

    // Conveyor dipilih: area ikut menyesuaikan.
    function pilihCV() {
        var c = $('#gk-cv').val();
        if (c) {
            var x = D.conveyors.filter(function (z) { return String(z.id) === String(c); })[0];
            if (x && $('#gk-area').val() !== x.area) {
                $('#gk-area').val(x.area).trigger('change.select2');
                opsiCV();
                $('#gk-cv').val(c).trigger('change.select2');
            }
        }
        draw();
    }

    // ── tampilan ────────────────────────────────────────────────────────────
    function draw() {
        if (!D) return;
        strip();
        ringkas();
        tabel();
    }

    function strip() {
        var G = [
            D.tabs.filter(function (t) { return t.shift === 1; }),
            D.tabs.filter(function (t) { return t.shift === 2; })
        ];
        $('#gk-strip').html(G.map(function (g, gi) {
            return '<div class="gk-grp" style="flex:' + g.length + ' 1 ' + (g.length * 70) + 'px">'
                + '<div class="f-s-12 fw-semibold text-secondary mb-1">Jadwal print ' + esc(D.date_label) + ' · Shift ' + (gi + 1) + '</div>'
                + '<div class="d-flex gap-1 co-row">' + g.map(tile).join('') + '</div></div>';
        }).join(''));
    }

    function tile(t) {
        var rows = barisTab(t.key);
        var done = rows.filter(function (r) { return !belum(r); }).length;
        var late = t.ended && rows.some(perlu);
        var K = isiTab(rows);
        var isSel = sel === t.key;
        var judul = (t.key === 'awal' ? 'Dua CO pertama sejak conveyor memakai Generate Kanban' : 'Print ' + t.label + ', ' + D.date_label + ', ' + t.start + ' - ' + t.end)
            + '. ' + (K.length ? 'Berisi rakit ' + K.map(function (k) { return rakit(k.r) + ' ' + k.r.slot.time + ' (' + k.n + ' CV)'; }).join(', ') : 'Tidak ada yang dicetak') + '.';
        return '<button type="button" class="co-tile ' + (t.now ? 'now ' : '') + (late ? 'late ' : '') + (isSel ? 'sel' : '') + '" data-tab="' + esc(t.key) + '" aria-pressed="' + isSel + '" title="' + esc(judul) + '">'
            + (isSel ? '<span class="co-pick" aria-hidden="true"><i class="fa-solid fa-eye"></i></span>' : '')
            + '<span class="d-flex justify-content-between gap-1"><b>' + (t.key === 'awal' ? 'Awal' : 'CO' + t.cutoff) + '</b><span>' + esc(t.start) + '</span></span>'
            + '<span class="co-tag">' + (t.now ? 'Sekarang' : late ? 'Terlambat' : '&nbsp;') + '</span>'
            + '<span class="d-block">' + (rows.length ? done + '/' + rows.length + ' CV' : 'Kosong') + '</span>'
            + '<span class="progress mt-1" style="height:4px"><span class="progress-bar bg-success" style="width:' + (rows.length ? done / rows.length * 100 : 0) + '%"></span></span>'
            + '</button>';
    }

    function ringkas() {
        var t = tab();
        if (!t) { $('#gk-act').html(''); return; }
        if (!D.conveyors.length) {
            $('#gk-act').html('<i class="fa-solid fa-circle-info me-1 text-primary"></i>'
                + 'Belum ada conveyor yang memakai Generate Kanban, atau conveyor itu di luar area Anda. '
                + 'Conveyor lain masih memakai Schedule Verification.');
            return;
        }
        var rows = barisTab(t.key).filter(cocok);
        var tg = pilihan(rows);
        var sum = function (j) { return rows.reduce(function (s, r) { return s + r[j]; }, 0); };
        var W = [];
        tg.forEach(function (r) { r.warnings.forEach(function (w) { W.push(r.cv + ' ' + nama(r.slot) + ': ' + w); }); });
        var k = t.now ? ['bg-warning-subtle text-dark border border-warning', 'Print sekarang']
            : t.ended ? (rows.some(perlu) ? ['bg-danger-subtle text-danger border border-danger-subtle', 'Terlambat'] : ['bg-secondary', 'Sudah lewat'])
            : ['bg-light text-dark border', 'Belum waktunya, boleh lebih awal'];

        if (ADMIN) {
            $('#gk-gen').prop('hidden', !tg.length).prop('disabled', busy)
                .html('<i class="fa-solid fa-gear"></i> Generate ' + tg.length + ' CV terpilih');
        }

        var hint;
        if (tg.length) {
            hint = tg.length + ' baris dicentang · ' + f(tg.reduce(function (s, r) { return s + r.qty_pending; }, 0)) + ' pcs dari saldo';
        } else if (rows.some(bisaGen)) {
            hint = 'Centang baris untuk generate beberapa CV sekaligus, atau tekan Generate di barisnya';
        } else if (rows.some(perlu) && !ADMIN) {
            hint = 'Generate dilakukan oleh Admin';
        } else {
            hint = 'Tidak ada yang perlu di-generate di jadwal print ini';
        }

        $('#gk-act').html('<div class="d-flex flex-wrap align-items-center gap-2">'
            + '<b class="f-s-15"><i class="fa-solid fa-print me-1"></i>' + (t.key === 'awal' ? 'Print awal' : 'Print ' + esc(t.label)) + '</b>'
            + (t.key === 'awal' ? '' : '<span>' + esc(D.date_label) + ' · ' + esc(t.start) + ' - ' + esc(t.end) + '</span>')
            + '<span class="badge ' + k[0] + '">' + k[1] + '</span>'
            + '<span>' + (rows.length ? 'berisi rakit ' + isiTab(rows).map(function (x) {
                return '<b>' + esc(rakit(x.r)) + '</b> ' + esc(x.r.slot.time) + (x.r.slot.cutoff === 5 ? ' (lembur)' : '') + ' · ' + x.n + ' CV';
            }).join(', ') : 'tidak ada yang dicetak') + '</span>'
            + '<span class="badge bg-primary">' + rows.length + ' CV</span>'
            + '<span class="badge bg-danger">' + f(sum('qty_keluar') + sum('qty_pending')) + ' pcs</span>'
            + '<span class="badge bg-success">' + f(sum('kc')) + ' cutting · ' + f(sum('ks')) + ' shikake</span>'
            + '<span class="text-secondary ms-lg-auto">' + esc(hint) + '</span></div>'
            + (W.length ? '<div class="mt-1 text-danger"><i class="fa-solid fa-triangle-exclamation me-1"></i>' + W.length
                + ' peringatan, tetap bisa di-generate selama tidak melebihi saldo: ' + esc(W.slice(0, 3).join('; ')) + (W.length > 3 ? '; dan lainnya' : '') + '</div>' : ''));
    }

    function tabel() {
        var t = tab();
        if (!t) { $('#gk-slots').html(''); return; }
        var rows = barisTab(t.key).filter(cocok);
        var bisa = rows.filter(bisaGen);
        var semua = bisa.length && bisa.every(function (r) { return pick[rk(r)]; });

        if (dt) { dtS = dt.search(); dtL = dt.page.len(); dt.destroy(); dt = null; }

        var html = '<table id="gk-table" class="table table-bordered table-striped table-sm align-middle gk-table" style="width:100%"><thead><tr>'
            + (ADMIN ? '<th width="3%" class="text-center"><input class="form-check-input" type="checkbox" id="gk-allc" aria-label="Pilih semua baris jadwal print ini" '
                + (semua ? 'checked' : '') + ' ' + (bisa.length ? '' : 'disabled') + '></th>' : '')
            + '<th width="3%">Num.</th><th width="10%">Conveyor</th><th width="8%">Rakit</th><th width="5%" class="text-center">Cap</th><th>Assy</th>'
            + '<th width="6%" class="text-center">Total</th><th width="6%" class="text-center">Cutting</th><th width="6%" class="text-center">Shikake</th>'
            + '<th width="9%" class="text-center">Status</th>' + (ADMIN ? '<th width="12%" class="text-end">#</th>' : '') + '</tr></thead><tbody>'
            + barisHtml(barisTab(t.key)) + '</tbody></table>';

        $('#gk-slots').html(html);

        var kosong = 'Tidak ada CV untuk jadwal print ini' + ($('#gk-area').val() || $('#gk-cv').val() ? ' dengan filter sekarang' : '');
        if ($.fn.DataTable) {
            // Filter area/conveyor dari dropdown, pencarian dari kotak DataTables.
            dt = $('#gk-table').DataTable({
                ordering: false,
                autoWidth: false,
                pageLength: dtL,
                lengthMenu: [10, 25, 50, 100],
                search: { search: dtS },
                language: { emptyTable: kosong, zeroRecords: 'Tidak ada CV yang cocok dengan pencarian' }
            });
            dt.on('search.dt', function () { ringkas(); });
        } else if (!rows.length) {
            $('#gk-slots').append('<p class="text-secondary text-center py-3 mb-0">' + esc(kosong) + '.</p>');
        }
    }

    function barisHtml(rows) {
        var a = $('#gk-area').val(), c = $('#gk-cv').val();
        return rows.filter(function (r) { return (!a || r.area === a) && (!c || String(r.cv_id) === String(c)); }).map(function (r, n) {
            var k = rk(r);
            var nn = function (j) { return r.generated.length || r[j] ? f(r[j]) : (belum(r) ? '<span class="text-secondary" title="Jumlah kanban diketahui sesudah generate">-</span>' : '0'); };
            return '<tr>'
                + (ADMIN ? '<td class="text-center">' + (bisaGen(r) ? '<input class="form-check-input" type="checkbox" id="p' + idn(k) + '" data-k="' + esc(k) + '" aria-label="Pilih ' + esc(r.cv) + ' ' + nama(r.slot) + '" ' + (pick[k] ? 'checked' : '') + (busy ? ' disabled' : '') + '>' : '') + '</td>' : '')
                + '<td>' + (n + 1) + '</td>'
                + '<td>' + esc(r.cv) + '<small class="d-block text-secondary f-s-11">' + esc(r.area) + '</small></td>'
                + '<td>' + esc(rakit(r)) + (r.slot.cutoff === 5 ? ' <span class="badge bg-warning text-dark gk-badge">lembur</span>' : '')
                + '<small class="d-block text-secondary f-s-11">' + esc(r.slot.time) + '</small></td>'
                + '<td class="text-center fw-semibold text-warning">' + f(r.slot.cap) + '</td>'
                + '<td>' + assyHtml(r) + r.warnings.map(function (w) {
                    return '<div class="text-danger f-s-12"><i class="fa-solid fa-triangle-exclamation me-1"></i>' + esc(w) + '</div>';
                }).join('') + '</td>'
                + '<td class="text-center' + (r.warnings.length ? ' text-danger fw-bold' : '') + '">' + f(r.qty_keluar + r.qty_pending) + '</td>'
                + '<td class="text-center">' + nn('kc') + '</td>'
                + '<td class="text-center">' + nn('ks') + '</td>'
                + '<td class="text-center"><span class="badge ' + STAT[r.status[0]] + '">' + esc(r.status[1]) + '</span>'
                + (r.printed && r.printed < r.kc + r.ks ? '<small class="d-block text-secondary f-s-11">' + f(r.printed) + ' diprint</small>' : '') + '</td>'
                + (ADMIN ? '<td class="text-end"><div class="d-flex flex-wrap justify-content-end gap-1">' + tombol(r, k) + '</div></td>' : '')
                + '</tr>';
        }).join('');
    }

    function tombol(r, k) {
        var dis = busy ? ' disabled' : '';
        var h = '';
        if (r.draft && r.can_edit) {
            h += '<button type="button" class="btn btn-secondary btn-sm" data-saran="' + esc(k) + '" title="Reset ke saran pembagian" aria-label="Reset ' + esc(r.cv) + ' ' + nama(r.slot) + ' ke saran pembagian"' + dis + '><i class="fa-solid fa-arrow-rotate-left"></i> Reset</button>';
        }
        if (bisaGen(r)) {
            h += '<button type="button" class="btn btn-primary btn-sm" data-gen="' + esc(k) + '" title="Generate baris ini" aria-label="Generate ' + esc(r.cv) + ' ' + nama(r.slot) + '"' + dis + '><i class="fa-solid fa-gear"></i> Generate</button>';
        }
        if (r.batal_id) {
            h += '<button type="button" class="btn btn-warning btn-sm" data-batal="' + esc(k) + '" title="Batalkan generate terakhir, qty kembali ke saldo" aria-label="Batalkan generate ' + esc(r.cv) + ' ' + nama(r.slot) + '"' + dis + '><i class="fa-solid fa-xmark"></i> Batal</button>';
        }
        return h;
    }

    function assyHtml(r) {
        var k = rk(r);
        var G = r.generated;
        var E = r.pending.filter(function (z) { return z.qty > 0 || r.draft; });
        var total = G.length + E.length;
        var btn = '<button type="button" class="btn btn-outline-primary btn-sm gk-addbtn" data-add="' + esc(k) + '" title="Tambah assy" aria-label="Tambah assy ke ' + esc(r.cv) + ' ' + nama(r.slot) + '"' + (busy ? ' disabled' : '') + '><i class="fa-solid fa-plus"></i></button>';
        var slot = function (i) { return r.addable && i === total - 1 ? btn : (r.addable ? '<span class="gk-addbtn" aria-hidden="true"></span>' : ''); };
        var lis = function (z) {
            return z.dates.map(function (d) { return ' <span class="badge bg-info gk-badge">listing ' + esc(d) + '</span>'; }).join('');
        };

        var h = total ? '' : (r.addable ? '<div class="gk-line justify-content-end">' + btn + '</div>' : '');
        h += G.map(function (z, i) {
            return '<div class="gk-line"><span class="gk-assy">' + esc(z.assy) + '</span>' + lis(z)
                + '<span class="badge bg-success-subtle text-success border ms-auto">keluar</span><b class="gk-q">' + f(z.qty) + '</b>' + slot(i) + '</div>';
        }).join('');
        h += E.map(function (z, j) {
            var i = G.length + j;
            var q = k + '|' + z.assy;
            var info = 'Saldo ' + z.assy + ': masuk dari SIREP ' + z.masuk + ', keluar ' + z.keluar + ', sisa ' + z.saldo + '. Qty CO ini paling banyak ' + z.batas + '.';
            var nilai = r.can_edit
                ? '<input type="number" class="form-control form-control-sm text-end gk-input" min="0" step="1" id="q' + idn(q) + '" data-q="' + esc(q) + '" value="' + z.qty + '" aria-label="Qty ' + esc(z.assy) + ' ' + esc(r.cv) + ' ' + nama(r.slot) + '"' + (busy ? ' disabled' : '') + '>'
                : '<b class="gk-q">' + f(z.qty) + '</b>';
            return '<div class="gk-line"><span class="gk-assy">' + esc(z.assy) + '</span>' + lis(z)
                + '<small class="' + (z.saldo < 0 ? 'text-danger' : 'text-secondary') + ' ms-auto" title="' + esc(info) + '">saldo ' + f(z.saldo) + '</small>'
                + nilai + slot(i) + '</div>';
        }).join('');
        return h;
    }

    // ── aksi ────────────────────────────────────────────────────────────────
    function kunci(on) {
        busy = on;
        draw();
    }

    function kirim(method, url, data) {
        return $.ajax({ url: url, method: method, data: data, headers: { 'X-CSRF-TOKEN': C.csrf } });
    }

    // Isi CO yang belum di-generate, per assy.
    function isian(r) {
        var o = {};
        r.pending.forEach(function (z) { o[z.assy] = z.qty; });
        return o;
    }

    function ubahQty(el) {
        var parts = String($(el).data('q')).split('|');
        // cv_id|tanggal|shift|CO|assy
        var assy = parts.slice(4).join('|');
        var k = parts.slice(0, 4).join('|');
        var r = cariBaris(k);
        if (!r) return;
        var q = Math.floor(Number(el.value));
        if (!(q >= 0) || el.value === '') {
            say('Isi qty dengan angka 0 atau lebih.', 'warning');
            draw();
            return;
        }
        var z = r.pending.filter(function (p) { return p.assy === assy; })[0];
        var lama = z ? z.qty : 0;
        var items = isian(r);
        items[assy] = q;
        var fid = el.id;
        simpanIsian(r, items, function (res) {
            var msg = res.message || '';
            var dipangkas = res.data && res.data.clamped && res.data.clamped[assy] !== undefined;
            if (!dipangkas) {
                msg = r.cv + ' ' + nama(r.slot) + ': ' + assy + ' menjadi ' + q + ' pcs.'
                    + (q < lama ? ' Sisanya ' + (lama - q) + ' pcs tetap di saldo dan masuk ke CO berikutnya.' : '');
            }
            say(msg, dipangkas ? 'warning' : 'success');
        }, fid);
    }

    function simpanIsian(r, items, ok, fokus) {
        kunci(true);
        kirim('POST', R.draft, { conveyor_id: r.cv_id, key: r.slot.key, items: items })
            .done(function (res) {
                load(D.date, true).always(function () {
                    ok(res);
                    if (fokus) $('#' + fokus).trigger('focus');
                });
            })
            .fail(function (xhr) {
                say(pesanGagal(xhr, 'Gagal menyimpan'), 'error');
                load(D.date, true);
            })
            .always(function () { busy = false; });
    }

    function resetIsian(r) {
        kunci(true);
        kirim('DELETE', R.draftReset, { conveyor_id: r.cv_id, key: r.slot.key })
            .done(function (res) { say(res.message); })
            .fail(function (xhr) { say(pesanGagal(xhr, 'Gagal reset'), 'error'); })
            .always(function () { busy = false; load(D.date, true); });
    }

    // Popup loading yang menahan layar sampai proses selesai. Tidak bisa ditutup:
    // menutupnya tidak menghentikan proses di server.
    function loading(judul, teks, persen) {
        if (typeof Swal === 'undefined') return;
        var html = '<div class="f-s-14 mb-2">' + teks + '</div>'
            + (persen == null ? '' : '<div class="progress" style="height:8px"><div class="progress-bar progress-bar-striped progress-bar-animated" style="width:' + persen + '%"></div></div>')
            + '<div class="f-s-12 text-secondary mt-2">Jangan tutup atau muat ulang halaman ini.</div>';
        if (Swal.isVisible() && Swal.getTitle() && Swal.getTitle().textContent === judul) {
            Swal.update({ html: html });
            Swal.showLoading();
            return;
        }
        Swal.fire({
            title: judul,
            html: html,
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false,
            didOpen: function () { Swal.showLoading(); }
        });
    }

    function isiAssy(rows) {
        return rows.map(function (z) {
            return '<div class="d-flex justify-content-between gap-3"><span>' + esc(z.assy) + '</span><b>' + f(z.qty) + '</b></div>';
        }).join('');
    }

    // Konfirmasi sebelum generate: CV, CO rakit, assy dan qty yang keluar dari saldo.
    function generate(list) {
        if (busy || !list.length) return;
        list = list.slice().sort(function (a, b) { return a.slot.start_at < b.slot.start_at ? -1 : a.slot.start_at > b.slot.start_at ? 1 : 0; });
        if (typeof Swal === 'undefined') {
            if (confirm('Generate ' + list.length + ' baris CV?')) jalankanGenerate(list);
            return;
        }
        var pcs = list.reduce(function (s, r) { return s + r.qty_pending; }, 0);
        var W = [];
        list.forEach(function (r) { r.warnings.forEach(function (w) { W.push(r.cv + ' ' + nama(r.slot) + ': ' + w); }); });
        var html = '<p class="f-s-14 mb-2">' + list.length + ' baris CV, <b>' + f(pcs) + ' pcs</b> keluar dari saldo SIREP dan dibuat kanbannya.</p>'
            + '<div class="text-start" style="max-height:320px;overflow:auto"><table class="table table-bordered table-sm align-top mb-0 f-s-13">'
            + '<thead><tr><th>Conveyor</th><th>Rakit</th><th>Assy</th><th class="text-end">Qty</th></tr></thead><tbody>'
            + list.map(function (r) {
                return '<tr><td>' + esc(r.cv) + '</td><td>' + esc(nama(r.slot)) + '<small class="d-block text-secondary">' + esc(r.slot.date_short) + ', ' + esc(r.slot.time) + '</small></td>'
                    + '<td colspan="2">' + isiAssy(r.pending.filter(function (z) { return z.qty > 0; })) + '</td></tr>';
            }).join('') + '</tbody></table></div>'
            + (W.length ? '<div class="text-danger text-start f-s-13 mt-2"><i class="fa-solid fa-triangle-exclamation me-1"></i>' + W.map(esc).join('<br>') + '</div>' : '')
            + '<p class="f-s-12 text-secondary mt-2 mb-0">Sesudah di-generate, print di halaman Print Cutting dan Print Shikake. Generate terakhir masih bisa dibatalkan selama kanbannya belum diprint.</p>';
        Swal.fire({
            icon: 'question',
            title: 'Generate kanban?',
            html: html,
            width: 720,
            showCancelButton: true,
            confirmButtonText: '<i class="fa-solid fa-gear me-1"></i> Ya, generate',
            cancelButtonText: 'Tidak',
            reverseButtons: true,
            focusCancel: true
        }).then(function (x) { if (x.isConfirmed) jalankanGenerate(list); });
    }

    // Generate berurutan menurut jam rakit. Bila satu baris gagal, baris CV yang sama
    // sesudahnya tidak dijalankan: urutan saldonya sudah tidak sesuai yang terlihat.
    function jalankanGenerate(list) {
        if (busy) return;
        kunci(true);
        var hasil = { ok: 0, kc: 0, ks: 0, pcs: 0, warn: [], gagal: [] };
        var cvGagal = {};
        // Id generate terakhir per CV: dari halaman, lalu dari hasil baris sebelumnya di daftar ini.
        var genTerakhir = {};
        var i = 0;
        var JUDUL = 'Generate kanban';

        loading(JUDUL, 'Menyiapkan...', list.length > 1 ? 0 : null);

        function next() {
            if (i >= list.length) return selesai();
            var r = list[i++];
            if (cvGagal[r.cv_id]) {
                hasil.gagal.push(r.cv + ' ' + nama(r.slot) + ': dilewati karena CO sebelumnya gagal');
                return next();
            }
            var items = isian(r);
            var sig = rk(r) + JSON.stringify(items);
            tokens[sig] = tokens[sig] || token();
            loading(JUDUL, 'Generate ' + i + ' dari ' + list.length + ': <b>' + esc(r.cv) + ' ' + esc(nama(r.slot)) + '</b> (' + f(r.qty_pending) + ' pcs)',
                list.length > 1 ? Math.round((i - 1) / list.length * 100) : null);
            if (genTerakhir[r.cv_id] === undefined) genTerakhir[r.cv_id] = r.gen_terakhir || 0;
            kirim('POST', R.generate, { conveyor_id: r.cv_id, key: r.slot.key, items: items, token: tokens[sig], gen_terakhir: genTerakhir[r.cv_id] })
                .done(function (res) {
                    delete tokens[sig];
                    var d = res.data || {};
                    if (d.generation_id) genTerakhir[r.cv_id] = d.generation_id;
                    hasil.ok++;
                    hasil.kc += d.circuit_count || 0;
                    hasil.ks += d.shikake_count || 0;
                    hasil.pcs += r.qty_pending;
                    (d.warnings || []).forEach(function (w) { hasil.warn.push(w); });
                    delete pick[rk(r)];
                })
                .fail(function (xhr) {
                    // 422 = ditolak dan tidak ada yang tersimpan; token boleh dibuang.
                    // Selain itu (jaringan putus, timeout) token disimpan untuk percobaan ulang.
                    if (xhr.status === 422) delete tokens[sig];
                    cvGagal[r.cv_id] = true;
                    hasil.gagal.push(r.cv + ' ' + nama(r.slot) + ': ' + pesanGagal(xhr, 'Generate gagal'));
                })
                .always(next);
        }

        function selesai() {
            busy = false;
            load(D.date, true);
            var pesan = hasil.ok
                ? f(hasil.pcs) + ' pcs keluar dari saldo, menjadi ' + f(hasil.kc) + ' kanban cutting dan ' + f(hasil.ks) + ' kanban shikake untuk ' + hasil.ok + ' baris CV.'
                : 'Tidak ada yang di-generate.';
            var html = '<p class="mb-2">' + esc(pesan) + '</p>'
                + (hasil.warn.length ? '<div class="text-warning text-start f-s-13 mb-2"><b>Peringatan:</b><br>' + hasil.warn.map(esc).join('<br>') + '</div>' : '')
                + (hasil.gagal.length ? '<div class="text-danger text-start f-s-13"><b>Gagal:</b><br>' + hasil.gagal.map(esc).join('<br>') + '</div>' : '');
            if (typeof Swal !== 'undefined') {
                Swal.fire({ icon: hasil.gagal.length ? (hasil.ok ? 'warning' : 'error') : 'success', title: 'Generate selesai', html: html });
            } else {
                say(pesan, hasil.gagal.length ? 'warning' : 'success');
            }
        }

        next();
    }

    function batal(r) {
        var jalan = function () {
            if (busy) return;
            kunci(true);
            loading('Membatalkan generate', 'Menghapus kanban <b>' + esc(r.cv) + ' ' + esc(rakit(r)) + '</b> dan mengembalikan qty ke saldo...', null);
            kirim('POST', R.cancel, { conveyor_id: r.cv_id, generation_id: r.batal_id })
                .done(function (res) {
                    if (typeof Swal !== 'undefined') Swal.fire({ icon: 'success', title: 'Generate dibatalkan', text: res.message });
                    else say(res.message);
                })
                .fail(function (xhr) {
                    if (typeof Swal !== 'undefined') Swal.fire({ icon: 'error', title: 'Batal gagal', text: pesanGagal(xhr, 'Batal gagal') });
                    else say(pesanGagal(xhr, 'Batal gagal'), 'error');
                })
                .always(function () { busy = false; load(D.date, true); });
        };
        if (typeof Swal === 'undefined') {
            if (confirm('Batalkan generate terakhir ' + r.cv + ' ' + nama(r.slot) + '?')) jalan();
            return;
        }
        var info = r.batal_info || { assy: r.generated, kc: r.kc, ks: r.ks };
        var lain = info.kc + info.ks < r.kc + r.ks
            || info.assy.reduce(function (s, z) { return s + z.qty; }, 0) < r.qty_keluar;
        Swal.fire({
            icon: 'warning',
            title: 'Batalkan generate?',
            html: '<p class="f-s-14 mb-2">Generate terakhir <b>' + esc(r.cv) + ' ' + esc(rakit(r)) + '</b> (' + esc(r.slot.time) + ') dibatalkan.</p>'
                + '<div class="text-start border rounded p-2 mb-2 f-s-13" style="max-height:240px;overflow:auto">' + isiAssy(info.assy) + '</div>'
                + (lain ? '<p class="f-s-13 text-secondary mb-2">CO ini juga berisi generate sebelumnya; yang itu tidak ikut dibatalkan.</p>' : '')
                + '<p class="f-s-13 mb-0"><b>' + f(info.kc) + '</b> kanban cutting dan <b>' + f(info.ks) + '</b> kanban shikake dihapus, '
                + 'qty kembali ke saldo, dan sisa lot dikembalikan. Nomor urut kanban tidak dimundurkan.</p>',
            showCancelButton: true,
            confirmButtonText: '<i class="fa-solid fa-xmark me-1"></i> Ya, batalkan',
            cancelButtonText: 'Tidak',
            confirmButtonColor: '#dc3545',
            reverseButtons: true,
            focusCancel: true
        }).then(function (x) { if (x.isConfirmed) jalan(); });
    }

    // ── tambah assy ─────────────────────────────────────────────────────────
    var addData = null;

    function addBuka(r) {
        addRow = r;
        addData = null;
        $('#gk-add-title').text('Tambah assy · ' + r.cv + ' · rakit ' + nama(r.slot) + ', ' + r.slot.date_short);
        $('#gk-add-body').html('<div class="text-center text-secondary py-3"><i class="fa-solid fa-spinner fa-spin me-2"></i>Memuat assy...</div>');
        addUpd();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gk-add-modal')).show();

        $.get(R.assyOptions, { conveyor_id: r.cv_id, key: r.slot.key }).done(function (res) {
            addData = res.data;
            var L = addData.items;
            if (!L.length) {
                $('#gk-add-body').html('<p class="text-secondary mb-0">Semua assy ' + esc(r.cv) + ' yang masih punya saldo sudah ada di baris ini.</p>');
                return;
            }
            $('#gk-add-body').html('<p class="f-s-13 text-secondary mb-2">Available = total dari SIREP dikurangi yang sudah di-generate dan yang sudah diisi manual di CO lain. Jadwal saran CO lain untuk assy itu berkurang sendiri.</p>'
                + '<div class="table-responsive"><table class="table table-bordered table-sm align-middle mb-0"><thead><tr><th width="4%"></th><th>Assy</th><th>Jadwal dari SIREP</th>'
                + '<th class="text-end">Total SIREP</th><th class="text-end">Sudah generate</th><th class="text-end">Available</th></tr></thead><tbody>'
                + L.map(function (a, n) {
                    var id = 'gk-a' + n;
                    return '<tr' + (a.available ? '' : ' class="text-secondary"') + '><td class="text-center"><input class="form-check-input" type="checkbox" id="' + id + '" data-a="' + n + '"' + (a.available ? '' : ' disabled') + '></td>'
                        + '<td><label class="fw-semibold" for="' + id + '">' + esc(a.assy) + '</label></td><td class="f-s-13">'
                        + a.jadwal.map(function (j) {
                            return '<div class="d-flex justify-content-between gap-3"><span>' + esc(j.label) + '</span><b>' + f(j.qty) + ' pcs</b></div>';
                        }).join('')
                        + '</td><td class="text-end">' + f(a.total) + '</td><td class="text-end">' + f(a.keluar) + '</td>'
                        + '<td class="text-end fw-bold ' + (a.available ? 'text-success' : '') + '">' + f(a.available) + '</td></tr>';
                }).join('') + '</tbody></table></div>');
        }).fail(function (xhr) {
            $('#gk-add-body').html('<p class="text-danger mb-0">' + esc(pesanGagal(xhr, 'Gagal memuat assy')) + '</p>');
        });
    }

    function addUpd() {
        var n = $('#gk-add-body input[data-a]:checked').length;
        $('#gk-add-ok').prop('disabled', !n || busy).html('<i class="fa-solid fa-plus"></i> Tambah' + (n ? ' ' + n + ' assy' : ''));
    }

    function addOk() {
        if (!addRow || !addData) return;
        var r = addRow;
        var items = $.extend({}, addData.current);
        var o = [];
        $('#gk-add-body input[data-a]:checked').each(function () {
            var a = addData.items[Number($(this).data('a'))];
            items[a.assy] = a.saran;
            o.push(a.assy + ' ' + a.saran + ' pcs');
        });
        if (!o.length) return;
        bootstrap.Modal.getOrCreateInstance(document.getElementById('gk-add-modal')).hide();
        simpanIsian(r, items, function (res) {
            var dipangkas = res.data && res.data.clamped && Object.keys(res.data.clamped).length;
            say(dipangkas ? res.message : o.join(', ') + ' masuk ke ' + r.cv + ' ' + nama(r.slot) + '. Ubah qty di baris bila perlu.', dipangkas ? 'warning' : 'success');
        });
    }

    // ── event ───────────────────────────────────────────────────────────────
    $(document).on('click', '#gk-strip [data-tab]', function () {
        var k = String($(this).data('tab'));
        if (k !== sel) { sel = k; pick = {}; }
        draw();
    });
    $(document).on('click', '#gk-gen', function () {
        var t = tab();
        if (t) generate(pilihan(barisTab(t.key)));
    });
    $(document).on('click', '[data-gen]', function () {
        var r = cariBaris(String($(this).data('gen')));
        if (r) generate([r]);
    });
    $(document).on('click', '[data-saran]', function () {
        var r = cariBaris(String($(this).data('saran')));
        if (r && !busy) resetIsian(r);
    });
    $(document).on('click', '[data-batal]', function () {
        var r = cariBaris(String($(this).data('batal')));
        if (r && !busy) batal(r);
    });
    $(document).on('click', '[data-add]', function () {
        var r = cariBaris(String($(this).data('add')));
        if (r && !busy) addBuka(r);
    });
    $(document).on('change', '#gk-add-body input[data-a]', addUpd);
    $(document).on('click', '#gk-add-ok', addOk);
    $(document).on('change', '#gk-allc', function () {
        var on = this.checked;
        barisTab(sel).filter(function (r) { return cocok(r) && bisaGen(r); }).forEach(function (r) {
            if (on) pick[rk(r)] = true; else delete pick[rk(r)];
        });
        draw();
    });
    $(document).on('change', '#gk-slots input[data-k]', function () {
        var k = String($(this).data('k'));
        if (this.checked) pick[k] = true; else delete pick[k];
        var id = this.id;
        draw();
        $('#' + id).trigger('focus');
    });
    $(document).on('change', '#gk-slots input[data-q]', function () {
        if (!busy) ubahQty(this);
    });
    $(document).on('click', '#gk-btn-reset', function () {
        $('#gk-area').val('').trigger('change.select2');
        opsiCV();
        $('#gk-cv').val('').trigger('change.select2');
        draw();
    });
    // Tanpa select2 (cadangan).
    $(document).on('change', '#gk-tgl', function () {
        if (!$.fn.select2 && D && this.value !== D.date) load(this.value, false);
    });

    $(function () {
        load(null, false);

        // Kapasitas dan listing SIREP diperbarui saat halaman dibuka, lewat jalur yang sama
        // dengan Dashboard (dengan pengaman throttle dan kunci). Bila SIREP tidak bisa
        // dihubungi, data terakhir tetap tampil dan banner menyebutkan kegagalannya.
        if (typeof initAssyAutoSync === 'function') {
            initAssyAutoSync({
                syncStatusUrl: R.syncStatus,
                generateUrl: R.autoSync,
                csrfToken: C.csrf,
                autoDays: 3,
                onSuccess: function () { if (D && !busy) load(D.date, true); }
            });
        }
    });
})(jQuery);
