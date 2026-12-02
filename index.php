<?php
require __DIR__ . "/data.php";

if (isset($_GET["selftest"]))
    jalankanSelfTest();

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!hash_equals($_SESSION["csrf"], (string) ($_POST["csrf"] ?? ""))) {
        kembali("index.php", "Sesi formulir kedaluwarsa. Silakan ulangi.", "err");
    }
    $aksi = (string) ($_POST["aksi"] ?? "");
    $id = (string) ($_POST["id"] ?? "");
    $in = fn(string $k): string => trim((string) ($_POST[$k] ?? ""));

    if ($aksi === "pesan") {
        $nama = mb_substr($in("nama"), 0, 80);
        $telp = $in("telp");
        [$uk, $wr, $jl] = [$in("ukuran"), $in("warna"), $in("jilid")];
        [$hal, $sal] = [(int) $in("halaman"), (int) $in("salinan")];
        $berkas = $_FILES["dokumen"] ?? ["error" => UPLOAD_ERR_NO_FILE];
        $ext = strtolower(pathinfo($berkas["name"] ?? "", PATHINFO_EXTENSION));

        $err = cekPesanan($nama, $telp, $uk, $wr, $jl, $hal, $sal) ?: match (true) {
            $berkas["error"] !== UPLOAD_ERR_OK => "Dokumen wajib diunggah (maksimal 10 MB).",
            $berkas["size"] > MAX_UPLOAD => "Ukuran file melebihi 10 MB.",
            !in_array($ext, EKSTENSI_IZIN, true) => "Format file tidak didukung.",
            default => "",
        };

        $namaSimpan = bin2hex(random_bytes(12)) . ".$ext";
        if ($err === "" && !move_uploaded_file($berkas["tmp_name"], DIR_UPLOADS . "/$namaSimpan"))
            $err = "Gagal menyimpan file ke server.";
        if ($err !== "")
            kembali("index.php#form-pesan", $err, "err");

        $dipakai = array_map(fn($x) => $x->nomor, semuaPesanan());
        do {
            $nomor = "PE-" . date("ymd") . "-" . strtoupper(bin2hex(random_bytes(3)));
        } while (in_array($nomor, $dipakai, true));

        $p = PesananCetak::dariArray([
            "id" => bin2hex(random_bytes(8)),
            "nomor" => $nomor,
            "nama" => $nama,
            "telp" => $telp,
            "ukuran" => $uk,
            "warna" => $wr,
            "jilid" => $jl,
            "halaman" => $hal,
            "salinan" => $sal,
            "catatan" => mb_substr($in("catatan"), 0, 200),
            "file" => $namaSimpan,
            "nama_file" => mb_substr(basename($berkas["name"]), 0, 120),
            "tanggal" => date("d-m-Y H:i"),
        ]);
        ubahPesanan(fn(array $ps) => [...$ps, $p]);
        catatLog("Pesanan masuk", "$nomor, $nama");
        kembali("index.php?nomor=" . urlencode($nomor) . "&telp=" . urlencode($telp) . "#panel-lacak", "Pesanan masuk antrean. Simpan kode $nomor.");
    }

    if ($aksi === "ubah") {
        $p = cari($id);
        if (!$p || !hash_equals($p->telp, $in("telp_lama")))
            kembali("index.php", "Pesanan tidak ditemukan.", "err");

        $lacak = "index.php?nomor=" . urlencode($p->nomor) . "&telp=" . urlencode($p->telp);
        $nama = mb_substr($in("nama"), 0, 80);
        $telp = $in("telp");
        [$uk, $wr, $jl] = [$in("ukuran"), $in("warna"), $in("jilid")];
        [$hal, $sal] = [(int) $in("halaman"), (int) $in("salinan")];
        $err = cekPesanan($nama, $telp, $uk, $wr, $jl, $hal, $sal);
        if ($err !== "")
            kembali("$lacak&ubah=1#form-pesan", $err, "err");

        $ubahan = ["nama" => $nama, "telp" => $telp, "ukuran" => $uk, "warna" => $wr, "jilid" => $jl, "halaman" => $hal, "salinan" => $sal, "catatan" => mb_substr($in("catatan"), 0, 200)];
        $diubah = false;
        ubahPesanan(function (array $ps) use ($id, $ubahan, &$diubah): array {
            foreach ($ps as $i => $x)
                if ($x->id === $id && $x->status === "Menunggu") {
                    $ps[$i] = PesananCetak::dariArray($ubahan + $x->toArray());
                    $diubah = true;
                }
            return $ps;
        });
        if (!$diubah)
            kembali("$lacak#panel-lacak", "Pesanan sudah diproses, tidak bisa diubah lagi.", "err");

        catatLog("Pesanan diubah", "$p->nomor, $nama");
        kembali("index.php?nomor=" . urlencode($p->nomor) . "&telp=" . urlencode($telp) . "#panel-lacak", "Pesanan $p->nomor berhasil diubah.");
    }

    kembali("index.php");
}

$semua = semuaPesanan();
$antrean = new AntreanCetakQueue();
$urutan = [];
foreach ($semua as $p) {
    if ($p->status === "Menunggu") {
        $antrean->enqueue($p);
        $urutan[$p->id] = $antrean->size();
    }
}

[$flashTipe, $flashPesan] = $_SESSION["flash"] ?? [null, null];
unset($_SESSION["flash"]);

$sedangLacak = isset($_GET["nomor"]);
$hasil = null;
foreach ($semua as $p) {
    if ($sedangLacak && strcasecmp($p->nomor, trim((string) $_GET["nomor"])) === 0 && strcasecmp($p->telp, trim((string) ($_GET["telp"] ?? ""))) === 0)
        $hasil = $p;
}

$ubah = (isset($_GET["ubah"]) && $hasil?->status === "Menunggu") ? $hasil : null;
$awal = fn(string $k, string|int $bawaan = "") => $ubah ? $ubah->toArray()[$k] : $bawaan;
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PrintEase: cetak dokumen tanpa antre</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,600..800&family=Instrument+Sans:wght@400..700&display=swap"
        rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: { kertas: "#F5F6F8", ink: "#18203A", pulpen: "#2340CC", hl: "#FFE53B", garis: "#DDE1EA", muted: "#5B6478" },
                    fontFamily: { sans: ["Instrument Sans", "system-ui", "sans-serif"], display: ["Bricolage Grotesque", "Instrument Sans", "sans-serif"] }
                }
            }
        };
    </script>
    <style type="text/tailwindcss">
        @layer base { h1, h2, h3 { @apply font-display tracking-tight; } }
        @layer components {
            .field { @apply w-full rounded-lg border border-garis bg-white px-3.5 py-2.5 text-[15px] transition placeholder:text-slate-500 focus:border-pulpen focus:outline-none focus:ring-2 focus:ring-pulpen/25; }
            .label { @apply mb-1.5 block text-sm font-medium; }
            .opt   { @apply block rounded-lg border border-garis bg-white px-3 py-2.5 transition hover:border-pulpen/60 peer-checked:border-pulpen peer-checked:bg-pulpen/5 peer-checked:ring-1 peer-checked:ring-pulpen peer-focus-visible:ring-2 peer-focus-visible:ring-pulpen; }
            .btn   { @apply inline-flex items-center justify-center gap-2 rounded-full bg-pulpen px-6 py-3 text-sm font-semibold text-white transition hover:bg-ink disabled:cursor-not-allowed disabled:opacity-50; }
            .btn-o { @apply inline-flex items-center justify-center rounded-full border border-garis bg-white px-4 py-2 text-sm font-medium transition hover:border-ink disabled:cursor-not-allowed disabled:opacity-40; }
        }
    </style>
    <style>
        :focus-visible {
            outline: 3px solid #2340CC;
            outline-offset: 2px;
        }
        .struk {
            -webkit-mask: conic-gradient(from -45deg at bottom, #0000, #000 1deg 89deg, #0000 90deg) 50% / 20px 100%;
            mask: conic-gradient(from -45deg at bottom, #0000, #000 1deg 89deg, #0000 90deg) 50% / 20px 100%;
        }
    </style>
</head>

<body class="min-h-screen bg-kertas font-sans text-ink antialiased selection:bg-hl">

    <header class="sticky top-0 z-30 border-b border-garis bg-kertas/90 backdrop-blur">
        <div class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-4 py-3 sm:px-6">
            <a href="index.php" class="flex items-center gap-2.5 font-display text-xl font-extrabold">
                <span class="grid h-8 w-8 place-items-center rounded-lg bg-pulpen" aria-hidden="true"><i
                        class="h-1.5 w-4 rounded-full bg-hl"></i></span>
                PrintEase
            </a>
            <a href="#panel-lacak" class="btn-o">Lacak</a>
        </div>
    </header>

    <main class="mx-auto max-w-7xl px-4 py-8 sm:px-6">

        <?php if ($flashPesan !== null): ?>
            <div role="<?= $flashTipe === "err" ? "alert" : "status" ?>"
                class="sticky top-[4.25rem] z-20 mb-6 flex items-center justify-between gap-4 rounded-xl border px-4 py-3 text-sm font-medium shadow-lg <?= $flashTipe === "err" ? "border-red-300 bg-red-50 text-red-900" : "border-emerald-300 bg-emerald-50 text-emerald-950" ?>">
                <span><?= aman($flashPesan) ?></span>
                <button type="button" onclick="this.parentElement.remove()"
                    class="text-lg leading-none opacity-60 hover:opacity-100" aria-label="Tutup pesan">×</button>
            </div>
        <?php endif ?>

        <?php if ($ubah): ?>
            <section class="pb-8 pt-2">
                <h1 class="text-3xl font-extrabold sm:text-4xl">Ubah pesanan <?= aman($ubah->nomor) ?></h1>
                <p class="mt-2 text-muted">Bisa diubah selama statusnya masih Menunggu. Dokumen tidak ikut diganti.
                    <a class="font-medium text-pulpen underline"
                        href="index.php?nomor=<?= urlencode($ubah->nomor) ?>&telp=<?= urlencode($ubah->telp) ?>#panel-lacak">Batal</a>
                </p>
            </section>
        <?php else: ?>
            <section class="grid items-center gap-10 pb-10 pt-4 md:grid-cols-[1.4fr_1fr] md:pb-14 md:pt-10">
                <div>
                    <h1 class="text-4xl font-extrabold leading-[1.05] sm:text-6xl">Kirim dokumen kapan saja, ambil saat selesai.</h1>
                    <p class="mt-4 max-w-lg text-lg text-muted">Unggah file, tentukan spesifikasi, dan bayar saat pesanan siap diambil.</p>
                    <a class="btn mt-7" href="#form-pesan">Mulai pesan</a>
                </div>

                <div class="relative w-full max-w-xs rounded-2xl bg-pulpen text-white md:justify-self-end">
                    <div class="p-6">
                        <p class="text-sm text-white/85">Jumlah antrean</p>
                        <p class="font-display text-8xl font-extrabold leading-none tabular-nums text-hl">
                            <?= $antrean->size() ?></p>
                        <p class="mt-1 text-sm text-white/85">pesanan</p>
                    </div>
                    <div class="relative border-t border-dashed border-white/40 p-6 text-sm">
                        <span class="absolute -left-3 -top-3 h-6 w-6 rounded-full bg-kertas" aria-hidden="true"></span>
                        <span class="absolute -right-3 -top-3 h-6 w-6 rounded-full bg-kertas" aria-hidden="true"></span>
                        <?php if ($antrean->isEmpty()): ?>
                            <p class="text-white/85">Antrean kosong saat ini.</p>
                        <?php else: ?>
                            <p class="text-white/85">Giliran berikutnya</p>
                            <p class="font-semibold tabular-nums"><?= aman($antrean->peek()->nomor) ?></p>
                        <?php endif ?>
                    </div>
                </div>
            </section>
        <?php endif ?>

        <div class="grid items-start gap-8 lg:grid-cols-[1.35fr_0.85fr]">

            <form id="form-pesan" method="post" enctype="multipart/form-data"
                class="scroll-mt-24 divide-y divide-garis rounded-2xl border border-garis bg-white">
                <?php if ($ubah): ?>
                    <?= kunciCsrf("ubah", $ubah->id) ?>
                    <input type="hidden" name="telp_lama" value="<?= aman($ubah->telp) ?>">
                <?php else: ?>
                    <?= kunciCsrf("pesan") ?>
                <?php endif ?>

                <div class="p-6 sm:p-8">
                    <h2 class="text-xl font-bold">Data pemesan</h2>
                    <div class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div><label class="label" for="nama">Nama lengkap</label><input class="field" id="nama"
                                name="nama" maxlength="80" autocomplete="name" placeholder="Masukkan Nama"
                                value="<?= aman($awal("nama")) ?>" required></div>
                        <div><label class="label" for="telp">Nomor telepon</label><input class="field" id="telp"
                                name="telp" type="tel" inputmode="numeric" autocomplete="tel" pattern="[0-9]{11,15}"
                                minlength="11" maxlength="15" title="Hanya angka, 11 sampai 15 digit"
                                placeholder="081234567890" value="<?= aman($awal("telp")) ?>" required></div>
                    </div>
                </div>

                <div class="space-y-5 p-6 sm:p-8">
                    <h2 class="text-xl font-bold">Spesifikasi cetak</h2>
                    <fieldset>
                        <legend class="label">Ukuran kertas</legend>
                        <div class="grid grid-cols-3 gap-2.5"><?php renderRadioCard("ukuran", TARIF_UKURAN, $awal("ukuran", "A4")) ?></div>
                    </fieldset>
                    <fieldset>
                        <legend class="label">Jenis cetakan</legend>
                        <div class="grid grid-cols-2 gap-2.5"><?php renderRadioCard("warna", TARIF_WARNA, $awal("warna", "hitam")) ?></div>
                    </fieldset>
                    <fieldset>
                        <legend class="label">Jilid</legend>
                        <div class="grid grid-cols-3 gap-2.5"><?php renderRadioCard("jilid", TARIF_JILID, $awal("jilid", "tanpa")) ?></div>
                    </fieldset>
                    <div class="grid grid-cols-2 gap-4">
                        <div><label class="label" for="halaman">Jumlah halaman</label><input class="field" id="halaman"
                                name="halaman" type="number" min="1" max="500" value="<?= aman($awal("halaman", 1)) ?>" required></div>
                        <div><label class="label" for="salinan">Jumlah salinan</label><input class="field" id="salinan"
                                name="salinan" type="number" min="1" max="100" value="<?= aman($awal("salinan", 1)) ?>" required></div>
                    </div>
                </div>

                <div class="space-y-5 p-6 sm:p-8">
                    <?php if (!$ubah): ?>
                        <h2 class="text-xl font-bold">Dokumen</h2>
                        <div>
                            <label class="label" for="dokumen">File dokumen</label>
                            <input id="dokumen" type="file" name="dokumen" required
                                accept=".<?= implode(",.", EKSTENSI_IZIN) ?>"
                                class="block w-full cursor-pointer rounded-xl border-2 border-dashed border-garis bg-kertas/60 p-4 text-sm transition hover:border-pulpen file:mr-4 file:rounded-full file:border-0 file:bg-ink file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white">
                            <p class="mt-1.5 text-xs text-muted"><?= strtoupper(implode(", ", EKSTENSI_IZIN)) ?>. Maksimal 10 MB.</p>
                        </div>
                    <?php endif ?>
                    <div>
                        <label class="label" for="catatan">Catatan <span class="font-normal text-muted">(opsional)</span></label>
                        <textarea class="field" id="catatan" name="catatan" rows="2" maxlength="200"
                            placeholder="Misalnya: cetak halaman 1–12 saja"><?= aman($awal("catatan")) ?></textarea>
                    </div>
                    <button id="btn-kirim" class="btn w-full !py-3.5 text-base"><?= $ubah ? "Simpan perubahan" : "Kirim pesanan" ?></button>
                </div>
            </form>

            <div class="space-y-10 lg:sticky lg:top-20">
                <aside class="[filter:drop-shadow(0_0_.5px_rgba(24,32,58,.45))_drop-shadow(0_8px_14px_rgba(24,32,58,.06))]">
                    <div class="struk bg-white px-6 pb-9 pt-6">
                        <h2 class="text-lg font-bold">Rincian biaya</h2>
                        <dl class="mt-4 space-y-2.5 text-sm">
                            <?php foreach (["ukuran" => "Kertas", "warna" => "Tinta", "volume" => "Volume", "cetak" => "Biaya cetak", "jilid" => "Biaya jilid"] as $k => $label): ?>
                                <div class="flex justify-between gap-4">
                                    <dt class="text-muted"><?= $label ?></dt>
                                    <dd class="text-right font-medium tabular-nums" data-bind="<?= $k ?>"></dd>
                                </div>
                            <?php endforeach ?>
                        </dl>
                        <div class="my-4 border-t border-dashed border-garis"></div>
                        <p class="text-sm text-muted">Total bayar</p>
                        <p class="font-display text-4xl font-extrabold tabular-nums"><span
                                class="[background:linear-gradient(transparent_55%,#FFE53B_55%)]" data-bind="total"
                                aria-live="polite"></span></p>
                        <p class="mt-3 text-xs text-muted">Pembayaran dilakukan di loket saat mengambil dokumen.</p>
                    </div>
                </aside>

                <section id="panel-lacak" class="scroll-mt-24">
                    <h2 class="text-xl font-bold">Lacak pesanan</h2>
                    <p class="mt-1 text-sm text-muted">Masukkan kode pesanan dan nomor telepon yang kamu pakai saat memesan.</p>
                    <form method="get" action="index.php#panel-lacak" class="mt-4 space-y-3">
                        <input class="field uppercase" name="nomor" value="<?= aman($_GET["nomor"] ?? "") ?>"
                            placeholder="PE-261125-A1B2C3" aria-label="Kode pesanan" required>
                        <div class="flex gap-2">
                            <input class="field" name="telp" value="<?= aman($_GET["telp"] ?? "") ?>"
                                placeholder="Nomor telepon pemesan" aria-label="Nomor telepon pemesan" required>
                            <button class="btn shrink-0 px-5">Cek</button>
                        </div>
                    </form>

                    <?php if ($hasil): $pos = array_search($hasil->status, STATUS_LIST, true);
                        $ke = $urutan[$hasil->id] ?? null; ?>
                        <div class="mt-5 rounded-xl border border-garis bg-white p-4">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-display text-lg font-bold tabular-nums"><?= aman($hasil->nomor) ?></span>
                                <span class="rounded-full px-3 py-1 text-xs font-semibold <?= STATUS_UI[$hasil->status] ?>"><?= aman($hasil->status) ?></span>
                            </div>
                            <p class="mt-2 text-sm text-muted"><strong
                                    class="text-ink"><?= aman($hasil->nama_file) ?></strong><br><?= aman($hasil->ringkasan()) ?>.
                                Total <strong class="text-ink"><?= rupiah($hasil->hitungTotal()) ?></strong>, rata-rata Rp
                                <?= number_format($hasil->biayaPerLembar(), 2, ",", ".") ?> per lembar.</p>
                            <p class="mt-2 text-sm"><?= aman($hasil->pesanStatus()) ?></p>
                            <?php if ($ke !== null): ?>
                                <p class="mt-2 text-sm font-semibold">Kamu di antrean ke-<?= $ke ?>.</p><?php endif ?>
                            <?php if ($hasil->status === "Menunggu" && !$ubah): ?>
                                <a href="?nomor=<?= urlencode($hasil->nomor) ?>&telp=<?= urlencode($hasil->telp) ?>&ubah=1#form-pesan"
                                    class="btn-o mt-3">Ubah pesanan</a>
                            <?php endif ?>
                            <div class="mt-4 grid grid-cols-4 gap-1.5">
                                <?php for ($i = 0; $i < count(STATUS_LIST); $i++): ?>
                                    <div>
                                        <div class="h-1.5 rounded-full <?= $i <= $pos ? "bg-pulpen" : "bg-garis" ?>"></div>
                                        <p class="mt-1.5 text-xs <?= $i === $pos ? "font-semibold" : "text-muted" ?>">
                                            <?= STATUS_LIST[$i] ?></p>
                                    </div>
                                <?php endfor ?>
                            </div>
                        </div>
                    <?php elseif ($sedangLacak): ?>
                        <p class="mt-4 rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-sm font-medium text-red-900"
                            role="alert">Pesanan tidak ditemukan. Periksa lagi kode dan nomor teleponnya.</p>
                    <?php endif ?>
                </section>
            </div>
        </div>

        <script>
            const TARIF = <?= json_encode(["u" => TARIF_UKURAN, "w" => TARIF_WARNA, "j" => TARIF_JILID]) ?>,
                form = document.getElementById("form-pesan"),
                btnKirim = form.querySelector("#btn-kirim"),
                rp = n => "Rp " + n.toLocaleString("id-ID");

            function hitung() {
                const [uk, wr, jl] = ["ukuran", "warna", "jilid"].map(k => form.elements[k].value),
                    hal = Math.max(0, +form.elements.halaman.value || 0),
                    sal = Math.max(0, +form.elements.salinan.value || 0),
                    cetak = hal * sal * TARIF.w[wr][1] * TARIF.u[uk][1],
                    jilid = sal * TARIF.j[jl][1],
                    v = {
                        ukuran: TARIF.u[uk][0], warna: TARIF.w[wr][0], volume: `${hal} hal × ${sal} salinan`,
                        cetak: rp(cetak), jilid: jilid ? rp(jilid) : "Gratis", total: rp(cetak + jilid)
                    };
                document.querySelectorAll("[data-bind]").forEach(el => el.textContent = v[el.dataset.bind]);
            }
            form.addEventListener("input", hitung);
            form.addEventListener("submit", () => btnKirim.disabled = true);
            window.addEventListener("pageshow", () => btnKirim.disabled = false);
            hitung();
        </script>

    </main>

    <footer class="py-10 text-center text-sm text-muted">PrintEase © 2026</footer>

</body>

</html>