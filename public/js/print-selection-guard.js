/**
 * Pengaman centang bulk print (Print Cutting & Print Shikake).
 *
 * Centangan disimpan di luar DOM supaya tetap ada saat pindah halaman tabel.
 * Akibatnya kanban yang dicentang di halaman lain ikut tercetak / ikut ditandai
 * "Tandai Sudah Print" walaupun tidak terlihat di layar. Kasus 10-12-2026
 * (AC90.NPR-07 shift 2): 10 kanban di halaman 1 berstatus printed padahal
 * operator hanya melihat 7 kanban di halaman 2.
 *
 * Sebelum print / tandai, operator diberi tahu kanban mana yang tidak tampil,
 * lalu memilih: hanya yang tampil, semua, atau batal.
 */
(function (window, $) {
    'use strict';

    function esc(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    /**
     * @param {string[]} ids          semua group id yang dicentang
     * @param {string[]} visibleIds   group id baris di halaman tabel yang sedang tampil
     * @param {Object}   opts
     * @param {string}   opts.action  kata kerja tombol, mis. "Print" / "Tandai"
     * @param {Object}   opts.labels  group id -> keterangan singkat (kode, CO, tanggal/shift)
     * @returns {Promise<string[]|null>} id yang jadi diproses; null = batal
     */
    async function confirmScope(ids, visibleIds, opts) {
        opts = opts || {};
        var visible = new Set(visibleIds || []);
        var shown = ids.filter(function (id) { return visible.has(id); });
        var hidden = ids.filter(function (id) { return !visible.has(id); });

        if (!hidden.length) {
            return ids;
        }

        var labels = opts.labels || {};
        var maxList = 15;
        var list = hidden.slice(0, maxList).map(function (id) {
            return '<li>' + esc(labels[id] || id) + '</li>';
        }).join('');
        if (hidden.length > maxList) {
            list += '<li>... dan ' + (hidden.length - maxList) + ' lainnya</li>';
        }

        var action = opts.action || 'Print';
        var result = await Swal.fire({
            icon: 'warning',
            title: 'Ada Kanban Tercentang di Halaman Lain',
            html: '<strong>' + hidden.length + '</strong> dari <strong>' + ids.length + '</strong> kanban yang '
                + 'dicentang <strong>tidak tampil</strong> di halaman ini:'
                + '<ul class="text-start small mt-2 mb-2" style="max-height:180px;overflow:auto">' + list + '</ul>'
                + 'Pilih kanban yang akan di-' + esc(action.toLowerCase()) + '.',
            showConfirmButton: shown.length > 0,
            confirmButtonText: action + ' yang tampil saja (' + shown.length + ')',
            showDenyButton: true,
            denyButtonText: action + ' semua (' + ids.length + ')',
            denyButtonColor: '#6c757d',
            showCancelButton: true,
            cancelButtonText: 'Batal',
            focusConfirm: shown.length > 0,
            focusCancel: shown.length === 0
        });

        if (result.isConfirmed) return shown;
        if (result.isDenied) return ids;
        return null;
    }

    window.PrintSelectionGuard = { confirmScope: confirmScope };
})(window, jQuery);
