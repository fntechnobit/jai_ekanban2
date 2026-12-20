/**
 * Print kanban PER KANBAN (Print Cutting & Print Shikake).
 *
 * Dulu semua tiket bulk print dikirim sebagai SATU job qz.print() lalu status
 * printed disimpan sekaligus di akhir. Kalau print terputus di tengah, tidak ada
 * yang tersimpan padahal sebagian tiket sudah keluar. Sekarang tiap kanban (group
 * id = satu baris di tabel, bisa beberapa issue/tiket) dikirim sebagai job sendiri,
 * dan status printed-nya disimpan begitu job itu diterima printer. Popup Allow QZ
 * cukup sekali karena perintah QZ ditandatangani server (lihat qz-print.js).
 *
 * Alur halaman: cek izin + ambil tiket + muat gambar (seperti dulu), lalu
 *   const plan = KanbanBulkPrint.groupTickets(stack, ids);
 *   const result = await KanbanBulkPrint.run({ groups: plan.groups, missing: plan.missing, ... });
 *   await KanbanBulkPrint.showReport(result, { ... });
 */
(function () {
    'use strict';

    // Status hasil per kanban
    var OK = 'ok';                         // terkirim ke printer + status printed tersimpan
    var STATUS_FAILED = 'status_failed';   // terkirim ke printer, status GAGAL disimpan
    var PRINT_FAILED = 'print_failed';     // error saat dikirim - mungkin sebagian tercetak
    var RENDER_FAILED = 'render_failed';   // gagal disiapkan - belum ada yang dikirim
    var SKIPPED = 'skipped';               // tidak diproses (dihentikan)
    var NO_TICKET = 'no_ticket';           // server tidak mengembalikan tiket untuk kanban ini

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function errText(err) {
        if (!err) return 'Tidak diketahui';
        return err.message ? err.message : String(err);
    }

    /**
     * Kelompokkan tiket di stack per kanban (data-group-id di tiket atau
     * pembungkusnya), urut sesuai kemunculan pertama = urutan cetak server.
     * unassigned = tiket tanpa group id / group yang tidak diminta: print harus
     * dibatalkan karena status tiket itu tidak bisa disimpan ke kanban yang benar.
     */
    function groupTickets(stackRoot, requestedIds) {
        var requested = {};
        requestedIds.forEach(function (id) { requested[String(id)] = true; });

        var map = {};
        var order = [];
        var unassigned = 0;

        Array.prototype.forEach.call(stackRoot.querySelectorAll('.ticket'), function (t) {
            var holder = t.closest('[data-group-id]');
            var gid = holder ? String(holder.getAttribute('data-group-id')) : '';
            if (!gid || !requested[gid]) {
                unassigned++;
                return;
            }
            if (!map[gid]) {
                map[gid] = { id: gid, tickets: [] };
                order.push(map[gid]);
            }
            map[gid].tickets.push(t);
        });

        var missing = requestedIds.map(String).filter(function (id) { return !map[id]; });
        return { groups: order, missing: missing, unassigned: unassigned };
    }

    function labelOf(labels, id) {
        return (labels && labels[id]) ? labels[id] : id;
    }

    // ---------------------------------------------------------------- progress

    function progressHtml(total) {
        return ''
            + '<div class="kbp text-start">'
            + '  <div class="progress" style="height:22px">'
            + '    <div class="progress-bar progress-bar-striped progress-bar-animated kbp-bar" role="progressbar" style="width:0%">0 / ' + total + '</div>'
            + '  </div>'
            + '  <div class="mt-3 fw-semibold kbp-current" style="word-break:break-word">Menyiapkan...</div>'
            + '  <div class="small text-muted kbp-step">&nbsp;</div>'
            + '  <div class="d-flex flex-wrap justify-content-center gap-3 mt-3 small">'
            + '    <span class="text-success"><i class="fa-solid fa-circle-check"></i> Berhasil: <b class="kbp-ok">0</b></span>'
            + '    <span class="text-warning"><i class="fa-solid fa-triangle-exclamation"></i> Status gagal: <b class="kbp-status">0</b></span>'
            + '    <span class="text-danger"><i class="fa-solid fa-circle-xmark"></i> Gagal: <b class="kbp-fail">0</b></span>'
            + '  </div>'
            + '  <div class="text-center mt-3">'
            + '    <button type="button" class="btn btn-sm btn-outline-danger kbp-stop">'
            + '      <i class="fa-solid fa-circle-stop"></i> Hentikan setelah kanban ini'
            + '    </button>'
            + '  </div>'
            + '</div>';
    }

    /**
     * Jalankan print per kanban. Tidak pernah melempar error: semua kegagalan
     * dicatat per kanban di hasil.
     *
     * opts.groups      [{id, tickets}] dari groupTickets()
     * opts.missing     group id tanpa tiket
     * opts.labels      group id -> keterangan untuk layar
     * opts.buildJobs   async (tickets) => data raw QZ untuk tiket-tiket itu
     * opts.send        async (jobs) => kirim ke printer (qz.print)
     * opts.saveStatus  async (groupId) => {ok, message}
     */
    async function run(opts) {
        var groups = opts.groups || [];
        var labels = opts.labels || {};
        var total = groups.length;
        var items = [];
        var stopRequested = false;
        var stopReason = null;
        var startedAt = Date.now();

        (opts.missing || []).forEach(function (id) {
            items.push({ id: id, label: labelOf(labels, id), tickets: 0, status: NO_TICKET,
                message: 'Tidak ada tiket dari server (kanban mungkin sudah di-generate ulang)' });
        });

        Swal.fire({
            title: 'Print ' + total + ' Kanban',
            html: progressHtml(total),
            allowOutsideClick: false,
            allowEscapeKey: false,
            showConfirmButton: false,
            width: 560
        });

        var root = Swal.getHtmlContainer();
        var q = function (sel) { return root ? root.querySelector(sel) : null; };
        var counts = { ok: 0, status: 0, fail: 0 };

        var stopBtn = q('.kbp-stop');
        if (stopBtn) {
            stopBtn.addEventListener('click', function () {
                stopRequested = true;
                stopBtn.disabled = true;
                stopBtn.innerHTML = '<i class="fa-solid fa-hourglass-half"></i> Berhenti sesudah kanban yang sedang berjalan...';
            });
        }

        function setText(sel, text) {
            var el = q(sel);
            if (el) el.textContent = text;
        }

        function setBar(done) {
            var bar = q('.kbp-bar');
            if (!bar) return;
            var pct = total ? Math.round(done * 100 / total) : 100;
            bar.style.width = pct + '%';
            bar.textContent = done + ' / ' + total;
        }

        function bump(key) {
            counts[key]++;
            setText('.kbp-' + key, counts[key]);
        }

        for (var i = 0; i < groups.length; i++) {
            var g = groups[i];
            var label = labelOf(labels, g.id);

            if (stopRequested || stopReason) {
                items.push({ id: g.id, label: label, tickets: g.tickets.length, status: SKIPPED,
                    message: stopReason ? 'Tidak diproses - print berhenti karena error sebelumnya' : 'Tidak diproses - dihentikan operator' });
                continue;
            }

            setText('.kbp-current', 'Kanban ' + (i + 1) + ' / ' + total + ': ' + label);
            setText('.kbp-step', 'Menyiapkan ' + g.tickets.length + ' tiket...');

            // 1. Render tiket -> data printer. Gagal di sini = belum ada kertas keluar.
            var jobs;
            try {
                jobs = await opts.buildJobs(g.tickets);
            } catch (err) {
                console.error('KanbanBulkPrint render ' + g.id, err);
                items.push({ id: g.id, label: label, tickets: g.tickets.length, status: RENDER_FAILED,
                    message: errText(err) });
                bump('fail');
                setBar(i + 1);
                continue;
            }

            // 2. Kirim ke printer. Gagal di sini: sebagian tiket kanban ini mungkin sudah
            // keluar, dan printernya bermasalah - kanban berikutnya tidak dilanjutkan.
            setText('.kbp-step', 'Mengirim ' + g.tickets.length + ' tiket ke printer...');
            try {
                await opts.send(jobs);
            } catch (err) {
                console.error('KanbanBulkPrint send ' + g.id, err);
                items.push({ id: g.id, label: label, tickets: g.tickets.length, status: PRINT_FAILED,
                    message: errText(err) });
                bump('fail');
                setBar(i + 1);
                stopReason = 'printer';
                continue;
            }

            // 3. Simpan status printed kanban ini (saveStatus sudah mencoba ulang).
            // Gagal = jaringan/sesi bermasalah: berhenti, supaya tidak menumpuk kertas
            // tercetak yang statusnya tidak tersimpan.
            setText('.kbp-step', 'Menyimpan status print...');
            var saved;
            try {
                saved = await opts.saveStatus(g.id);
            } catch (err) {
                saved = { ok: false, message: errText(err) };
            }
            if (saved && saved.ok) {
                items.push({ id: g.id, label: label, tickets: g.tickets.length, status: OK });
                bump('ok');
            } else {
                items.push({ id: g.id, label: label, tickets: g.tickets.length, status: STATUS_FAILED,
                    message: (saved && saved.message) || 'Tidak diketahui' });
                bump('status');
                stopReason = 'status';
            }
            setBar(i + 1);
        }

        setText('.kbp-current', 'Selesai memproses kanban.');
        setText('.kbp-step', 'Memuat ulang daftar kanban...');
        if (stopBtn) stopBtn.remove();
        var bar = q('.kbp-bar');
        if (bar) bar.classList.remove('progress-bar-animated');

        return {
            items: items,
            stoppedBy: stopReason || (stopRequested ? 'operator' : null),
            durationMs: Date.now() - startedAt
        };
    }

    // ------------------------------------------------------------------ report

    var SECTIONS = [
        { status: STATUS_FAILED, cls: 'warning', icon: 'fa-triangle-exclamation',
          title: 'Tercetak, status BELUM tersimpan',
          hint: 'Tiket sudah keluar dari printer. Jangan print ulang - klik <b>Simpan Ulang Status</b>.' },
        { status: PRINT_FAILED, cls: 'danger', icon: 'fa-circle-xmark',
          title: 'Terputus saat dikirim ke printer',
          hint: 'Sebagian tiket kanban ini <b>mungkin sudah tercetak</b>. Cek kertas: bila tiketnya lengkap, centang lalu <b>Tandai Sudah Print</b>; bila tidak, print ulang.' },
        { status: RENDER_FAILED, cls: 'danger', icon: 'fa-circle-xmark',
          title: 'Gagal disiapkan (belum tercetak)',
          hint: 'Belum ada tiket yang dikirim - aman untuk print ulang.' },
        { status: NO_TICKET, cls: 'secondary', icon: 'fa-circle-question',
          title: 'Tidak ada tiket',
          hint: 'Server tidak mengembalikan tiket. Muat ulang daftar lalu cek kanban ini.' },
        { status: SKIPPED, cls: 'secondary', icon: 'fa-forward',
          title: 'Tidak diproses',
          hint: 'Belum ada tiket yang dikirim - masih tercentang, bisa langsung print ulang.' },
        { status: OK, cls: 'success', icon: 'fa-circle-check',
          title: 'Berhasil (tercetak + status tersimpan)', hint: '' }
    ];

    function countBy(items, status) {
        return items.filter(function (it) { return it.status === status; }).length;
    }

    function reportHtml(result) {
        var items = result.items;
        var okCount = countBy(items, OK);
        var ticketCount = items.reduce(function (a, it) {
            return a + ((it.status === OK || it.status === STATUS_FAILED) ? it.tickets : 0);
        }, 0);

        var html = '<div class="text-start small">';
        html += '<div class="mb-2">Kanban berhasil: <b>' + okCount + '</b> dari <b>' + items.length + '</b>'
            + ' &middot; Tiket terkirim: <b>' + ticketCount + '</b>'
            + ' &middot; Waktu: <b>' + Math.max(1, Math.round(result.durationMs / 1000)) + ' detik</b></div>';

        if (result.stoppedBy === 'printer') {
            html += '<div class="alert alert-danger py-2 mb-2">Print dihentikan: printer/QZ Tray error. Periksa printer (kertas, kabel, QZ Tray) sebelum print ulang.</div>';
        } else if (result.stoppedBy === 'status') {
            html += '<div class="alert alert-warning py-2 mb-2">Print dihentikan: status print tidak bisa disimpan ke server (jaringan / sesi login). Kanban sisanya belum dicetak.</div>';
        } else if (result.stoppedBy === 'operator') {
            html += '<div class="alert alert-secondary py-2 mb-2">Print dihentikan oleh operator.</div>';
        }

        SECTIONS.forEach(function (sec) {
            var list = items.filter(function (it) { return it.status === sec.status; });
            if (!list.length) return;

            var rows = list.map(function (it) {
                return '<li>' + esc(it.label)
                    + (it.tickets ? ' <span class="text-muted">(' + it.tickets + ' tiket)</span>' : '')
                    + (it.message ? '<br><span class="text-muted">' + esc(it.message) + '</span>' : '')
                    + '</li>';
            }).join('');

            var body = '<ul class="mb-0 ps-3" style="max-height:180px;overflow:auto">' + rows + '</ul>';
            var head = '<i class="fa-solid ' + sec.icon + '"></i> ' + sec.title + ': <b>' + list.length + '</b>';

            if (sec.status === OK) {
                html += '<details class="mt-2"><summary class="text-success">' + head + '</summary>' + body + '</details>';
            } else {
                html += '<div class="border border-' + sec.cls + ' rounded p-2 mt-2">'
                    + '<div class="text-' + (sec.cls === 'secondary' ? 'body' : sec.cls) + ' fw-semibold">' + head + '</div>'
                    + (sec.hint ? '<div class="text-muted mb-1">' + sec.hint + '</div>' : '')
                    + body + '</div>';
            }
        });

        html += '</div>';
        return html;
    }

    /**
     * Laporan akhir. Bila ada kanban yang tercetak tetapi statusnya gagal disimpan,
     * sediakan tombol Simpan Ulang Status (tanpa mencetak ulang).
     *
     * opts.retrySave   async (groupId) => {ok, message}
     * opts.afterRetry  async () => muat ulang tabel
     */
    async function showReport(result, opts) {
        opts = opts || {};
        while (true) {
            var items = result.items;
            var pendingSave = items.filter(function (it) { return it.status === STATUS_FAILED; });
            var allOk = items.length > 0 && countBy(items, OK) === items.length;

            var choice = await Swal.fire({
                icon: allOk ? 'success' : (countBy(items, OK) > 0 ? 'warning' : 'error'),
                title: allOk ? 'Print Selesai' : 'Laporan Print',
                html: reportHtml(result),
                width: 680,
                showCancelButton: pendingSave.length > 0,
                confirmButtonText: pendingSave.length > 0
                    ? 'Simpan Ulang Status (' + pendingSave.length + ')'
                    : 'Tutup',
                cancelButtonText: 'Tutup',
                allowOutsideClick: pendingSave.length === 0,
                allowEscapeKey: pendingSave.length === 0
            });

            if (!pendingSave.length || !choice.isConfirmed || !opts.retrySave) return result;

            Swal.fire({
                title: 'Menyimpan status print...',
                html: '0 / ' + pendingSave.length,
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: function () { Swal.showLoading(); }
            });

            for (var i = 0; i < pendingSave.length; i++) {
                var it = pendingSave[i];
                var res;
                try {
                    res = await opts.retrySave(it.id);
                } catch (err) {
                    res = { ok: false, message: errText(err) };
                }
                if (res && res.ok) {
                    it.status = OK;
                    it.message = null;
                } else {
                    it.message = (res && res.message) || 'Tidak diketahui';
                }
                var c = Swal.getHtmlContainer();
                if (c) c.textContent = (i + 1) + ' / ' + pendingSave.length;
            }

            if (opts.afterRetry) await opts.afterRetry();
        }
    }

    window.KanbanBulkPrint = {
        groupTickets: groupTickets,
        run: run,
        showReport: showReport,
        STATUS: { OK: OK, STATUS_FAILED: STATUS_FAILED, PRINT_FAILED: PRINT_FAILED,
            RENDER_FAILED: RENDER_FAILED, SKIPPED: SKIPPED, NO_TICKET: NO_TICKET }
    };
})();
