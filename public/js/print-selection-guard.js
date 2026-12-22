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

    /**
     * Jalankan print, dan minta konfirmasi browser bila halaman ditutup atau di-refresh sebelum selesai:
     * tiket yang sudah terkirim ke printer belum sempat disimpan statusnya, sehingga tampil "belum
     * print" lalu tercetak dua kali.
     *
     * @param {function(): Promise} cetak
     */
    async function selamaPrint(cetak) {
        function tahan(e) {
            e.preventDefault();
            e.returnValue = '';
        }

        window.addEventListener('beforeunload', tahan);
        try {
            return await cetak();
        } finally {
            window.removeEventListener('beforeunload', tahan);
        }
    }

    /**
     * Penanda tab ini, supaya server bisa membedakan dua layar yang mencetak kanban yang sama.
     * Disimpan di sessionStorage: sesudah refresh (mis. printer mati lalu dicoba lagi) tetap layar
     * yang sama, sedangkan tab lain di PC yang sama dianggap layar lain.
     */
    var layar = simpanLayar(false);

    function simpanLayar(ganti) {
        var baru = Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
        try {
            var lama = sessionStorage.getItem('ekanban.layar');
            if (lama && !ganti) return lama;
            sessionStorage.setItem('ekanban.layar', baru);
        } catch (e) { /* penyimpanan dimatikan browser: cukup penanda halaman ini */ }
        return baru;
    }

    // Tab hasil "Duplicate" ikut menyalin sessionStorage. Tab baru bertanya saat dibuka; tab lama yang
    // memakai penanda yang sama menjawab, lalu tab baru membuat penandanya sendiri.
    try {
        var muatan = Math.random().toString(36).slice(2);
        var saluran = new BroadcastChannel('ekanban.layar');
        saluran.onmessage = function (e) {
            var p = e.data || {};
            if (p.tanya === layar && p.dari !== muatan) saluran.postMessage({ dipakai: layar, untuk: p.dari });
            else if (p.dipakai === layar && p.untuk === muatan) layar = simpanLayar(true);
        };
        saluran.postMessage({ tanya: layar, dari: muatan });
    } catch (e) { /* browser lama tanpa BroadcastChannel */ }

    async function kirim(url, csrf, data) {
        var res = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(Object.assign({ layar: layar }, data))
        });
        return res.json();
    }

    /**
     * Minta izin cetak ke server, sebelum ada yang dikirim ke printer. Bila kanbannya sedang dicetak
     * dari layar lain, operator memilih batal atau tetap mencetak.
     *
     * @param {function} tampilkanProses  memunculkan lagi jendela proses sesudah pertanyaan dijawab
     * @returns {Promise<Object>} jawaban server; {ok: false, dibatalkan: true} bila operator batal
     */
    async function mintaIzin(url, csrf, ids, tampilkanProses) {
        var jawaban = await kirim(url, csrf, { ids: ids, check_only: true });
        if (!jawaban.sedang_dicetak) return jawaban;

        var pilih = await Swal.fire({
            icon: 'warning',
            title: 'Sedang dicetak di layar lain',
            text: jawaban.message,
            showCancelButton: true,
            confirmButtonText: 'Tetap cetak',
            cancelButtonText: 'Batal',
            focusCancel: true
        });
        if (!pilih.isConfirmed) return { ok: false, dibatalkan: true };

        tampilkanProses();
        return kirim(url, csrf, { ids: ids, check_only: true, paksa: true });
    }

    /** Print batal sebelum ada tiket yang dikirim: lepaskan izinnya. Gagal pun izinnya kedaluwarsa sendiri. */
    function lepasIzin(url, csrf, ids) {
        kirim(url, csrf, { ids: ids, lepas: true }).catch(function () {});
    }

    window.PrintSelectionGuard = {
        confirmScope: confirmScope,
        selamaPrint: selamaPrint,
        mintaIzin: mintaIzin,
        lepasIzin: lepasIzin
    };
})(window, jQuery);
