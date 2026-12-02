<?php
require __DIR__ . "/data.php";

$isAdmin = !empty($_SESSION["admin"]);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!hash_equals($_SESSION["csrf"], (string) ($_POST["csrf"] ?? ""))) {
        kembali("admin.php", "Sesi formulir kedaluwarsa. Silakan ulangi.", "err");
    }
    $aksi = (string) ($_POST["aksi"] ?? "");
    $id = (string) ($_POST["id"] ?? "");

    if ($aksi === "login") {
        if (hash_equals(ADMIN_USER, (string) ($_POST["user"] ?? "")) && hash_equals(ADMIN_PASS, (string) ($_POST["pass"] ?? ""))) {
            session_regenerate_id(true);
            $_SESSION["admin"] = true;
            catatLog("Operator masuk", "Konsol dibuka");
            kembali("admin.php");
        }
        kembali("admin.php", "Username atau password tidak cocok.", "err");
    }

    if ($aksi === "logout") {
        unset($_SESSION["admin"]);
        session_regenerate_id(true);
        kembali("admin.php");
    }

    if ($isAdmin && $aksi === "dequeue") {
        $diproses = null;
        ubahPesanan(function (array $ps) use (&$diproses): array {
            $q = new AntreanCetakQueue();
            foreach ($ps as $p)
                if ($p->status === "Menunggu")
                    $q->enqueue($p);
            $diproses = $q->dequeue();
            $diproses?->setStatus("Diproses");
            return $ps;
        });
        if ($diproses) {
            catatLog("Antrean diproses", $diproses->label());
            kembali("admin.php", "Mulai diproses: {$diproses->label()}.");
        }
        kembali("admin.php", "Tidak ada pesanan yang menunggu.", "err");
    }

    if ($isAdmin && $aksi === "status" && in_array($_POST["status"] ?? "", STATUS_LIST, true) && ($p = cari($id))) {
        $st = $_POST["status"];
        ubahPesanan(function (array $ps) use ($id, $st): array {
            foreach ($ps as $x)
                if ($x->id === $id)
                    $x->setStatus($st);
            return $ps;
        });
        catatLog("Status diubah", "{$p->nomor} menjadi $st");
    }

    if ($isAdmin && $aksi === "hapus" && ($p = cari($id))) {
        @unlink(DIR_UPLOADS . "/" . basename($p->file));
        ubahPesanan(fn(array $ps) => array_values(array_filter($ps, fn($x) => $x->id !== $id)));
        catatLog("Pesanan dihapus", $p->nomor);
    }

    if ($isAdmin && $aksi === "pop_log") {
        $log = null;
        ubahLog(function (RiwayatAktivitasStack $s) use (&$log): void {
            $log = $s->pop();
        });
        kembali("admin.php", $log ? "Log “{$log['judul']}” dihapus dari riwayat." : "Riwayat sudah kosong.", $log ? "ok" : "err");
    }

    $qs = (string) ($_POST["qs"] ?? "");
    kembali($qs !== "" ? "admin.php?$qs" : "admin.php");
}

// Unduh dokumen (khusus admin)
if ($isAdmin && isset($_GET["unduh"]) && ($p = cari((string) $_GET["unduh"])) && is_file($path = DIR_UPLOADS . "/" . basename($p->file))) {
    header("X-Content-Type-Options: nosniff");
    header("Content-Type: application/octet-stream");
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($p->nama_file));
    header("Content-Length: " . filesize($path));
    readfile($path);
    exit;
}

$semua = semuaPesanan();
$antrean = new AntreanCetakQueue();
$urutan = [];
$hitung = array_fill_keys(STATUS_LIST, 0);
$pendapatan = 0;
foreach ($semua as $p) {
    $hitung[$p->status]++;
    if ($p->status === "Menunggu") {
        $antrean->enqueue($p);
        $urutan[$p->id] = $antrean->size();
    }
    if ($p->status === "Diambil")
        $pendapatan += $p->hitungTotal();
}
$riwayat = new RiwayatAktivitasStack(bacaJson(FILE_LOGS));

[$flashTipe, $flashPesan] = $_SESSION["flash"] ?? [null, null];
unset($_SESSION["flash"]);

$filter = (string) ($_GET["s"] ?? "");
$kata = strtolower(trim((string) ($_GET["q"] ?? "")));
$daftar = array_filter($semua, fn($p) => ($filter === "" || $p->status === $filter) && str_contains(strtolower("$p->nomor $p->nama $p->telp"), $kata));
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Konsol Operator — PrintEase</title>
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
            .btn   { @apply inline-flex items-center justify-center gap-2 rounded-full bg-pulpen px-6 py-3 text-sm font-semibold text-white transition hover:bg-ink disabled:cursor-not-allowed disabled:opacity-50; }
            .btn-o { @apply inline-flex items-center justify-center rounded-full border border-garis bg-white px-4 py-2 text-sm font-medium transition hover:border-ink disabled:cursor-not-allowed disabled:opacity-40; }
        }
    </style>
    <style>
        :focus-visible {
            outline: 3px solid #2340CC;
            outline-offset: 2px;
        }
    </style>
</head>

<body class="min-h-screen bg-kertas font-sans text-ink antialiased selection:bg-hl">

    <header class="sticky top-0 z-30 border-b border-garis bg-kertas/90 backdrop-blur">
        <div class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-4 py-3 sm:px-6">
            <a href="admin.php" class="flex items-center gap-2.5 font-display text-xl font-extrabold">
                <span class="grid h-8 w-8 place-items-center rounded-lg bg-pulpen" aria-hidden="true"><i
                        class="h-1.5 w-4 rounded-full bg-hl"></i></span>
                PrintEase
            </a>
            <?php if ($isAdmin): ?>
                <div class="flex items-center gap-2">
                    <a href="admin.php" class="btn-o">Konsol</a>
                    <form method="post"><?= kunciCsrf("logout") ?><button class="btn-o">Keluar</button></form>
                </div>
            <?php endif ?>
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

        <?php if (!$isAdmin): ?>
            <section class="mx-auto my-12 max-w-md rounded-2xl border border-garis bg-white p-8">
                <h1 class="text-3xl font-extrabold">Masuk operator</h1>
                <p class="mt-2 text-muted">Akun demo sudah terisi. Tinggal klik masuk.</p>
                <form method="post" class="mt-6 space-y-4">
                    <?= kunciCsrf("login") ?>
                    <div><label class="label" for="user">Username</label><input class="field" id="user" name="user"
                            value="<?= ADMIN_USER ?>" required></div>
                    <div><label class="label" for="pass">Password</label><input class="field" id="pass" name="pass"
                            type="password" value="<?= ADMIN_PASS ?>" required></div>
                    <button class="btn w-full">Masuk sebagai admin demo</button>
                </form>
            </section>

        <?php else: ?>
            <section class="flex flex-wrap items-end justify-between gap-4 border-b border-garis pb-6">
                <div>
                    <h1 class="text-3xl font-extrabold sm:text-4xl">Daftar Pesanan</h1>
                    <p class="mt-1 text-muted">Melayani pesanan sesuai antrean.</p>
                </div>
                <form method="post">
                    <?= kunciCsrf("dequeue") ?>
                    <button class="btn" <?= $antrean->isEmpty() ? "disabled" : "" ?>>
                        Proses antrean berikutnya
                        <?php if (!$antrean->isEmpty()): ?><span
                                class="rounded-full bg-white/20 px-2 py-0.5 text-xs tabular-nums"><?= aman($antrean->peek()->nomor) ?></span><?php endif ?>
                    </button>
                </form>
            </section>

            <dl class="mt-6 grid grid-cols-2 gap-px overflow-hidden rounded-2xl border border-garis bg-garis lg:grid-cols-4">
                <?php foreach ([
                    ["Menunggu", $hitung["Menunggu"], "belum diproses"],
                    ["Diproses", $hitung["Diproses"], "sedang dikerjakan"],
                    ["Siap diambil", $hitung["Siap Diambil"], "menunggu di loket"],
                    ["Pendapatan", rupiah($pendapatan), "dari {$hitung['Diambil']} pesanan diambil"],
                ] as [$judul, $angka, $ket]): ?>
                    <div class="bg-white p-5">
                        <dt class="text-sm text-muted"><?= $judul ?></dt>
                        <dd class="mt-1 font-display text-3xl font-bold tabular-nums"><?= $angka ?></dd>
                        <p class="text-xs text-muted"><?= $ket ?></p>
                    </div>
                <?php endforeach ?>
            </dl>

            <div class="mt-8 grid items-start gap-6 xl:grid-cols-[1.65fr_0.85fr]">

                <section class="rounded-2xl border border-garis bg-white">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-garis p-4">
                        <div class="flex flex-wrap gap-1.5" role="group" aria-label="Filter status">
                            <?php foreach (["", ...STATUS_LIST] as $st): ?>
                                <a href="<?= $st !== "" ? "?s=" . urlencode($st) : "admin.php" ?>" <?= $filter === $st ? "aria-current='true'" : "" ?>
                                    class="rounded-full px-3.5 py-1.5 text-sm font-medium transition <?= $filter === $st ? "bg-ink text-white" : "bg-kertas text-muted hover:text-ink" ?>">
                                    <?= $st ?: "Semua" ?> <span
                                        class="tabular-nums opacity-70"><?= $st !== "" ? $hitung[$st] : count($semua) ?></span>
                                </a>
                            <?php endforeach ?>
                        </div>
                        <form class="w-full sm:w-64">
                            <input type="hidden" name="s" value="<?= aman($filter) ?>">
                            <input class="field !py-2 !text-sm" type="search" name="q" value="<?= aman($_GET["q"] ?? "") ?>"
                                placeholder="Cari kode, nama, atau no. telepon" aria-label="Cari pesanan">
                        </form>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[760px] text-left text-sm">
                            <thead class="border-b border-garis text-muted">
                                <tr>
                                    <th class="p-4 font-medium">Pesanan</th>
                                    <th class="p-4 font-medium">Pemesan</th>
                                    <th class="p-4 font-medium">Cetakan</th>
                                    <th class="p-4 font-medium">Total</th>
                                    <th class="p-4 font-medium">Status</th>
                                    <th class="p-4"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-garis">
                                <?php foreach ($daftar as $p):
                                    $ke = $urutan[$p->id] ?? null; ?>
                                    <tr class="align-top <?= $ke === 1 ? "bg-hl/20" : "" ?>">
                                        <td class="p-4">
                                            <span class="font-semibold tabular-nums"><?= aman($p->nomor) ?></span>
                                            <?php if ($ke !== null): ?><span
                                                    class="ml-1.5 rounded-full px-2 py-0.5 text-xs font-semibold <?= $ke === 1 ? "bg-hl" : "bg-kertas" ?>">antrean
                                                    <?= $ke ?></span><?php endif ?>
                                            <p class="text-xs text-muted tabular-nums"><?= aman($p->tanggal) ?></p>
                                        </td>
                                        <td class="p-4"><span class="font-medium"><?= aman($p->nama) ?></span>
                                            <p class="text-xs text-muted"><?= aman($p->telp) ?></p>
                                        </td>
                                        <td class="max-w-xs p-4">
                                            <?= aman($p->ringkasan()) ?>
                                            <?php if ($p->catatan !== ""): ?>
                                                <p class="mt-1 text-xs italic text-muted">“<?= aman($p->catatan) ?>”</p>
                                            <?php endif ?>
                                            <a href="?unduh=<?= urlencode($p->id) ?>"
                                                class="mt-1 block truncate font-medium text-pulpen underline"><?= aman($p->nama_file) ?></a>
                                        </td>
                                        <td class="p-4 font-semibold tabular-nums"><?= rupiah($p->hitungTotal()) ?></td>
                                        <td class="p-4">
                                            <form method="post">
                                                <?= kunciCsrf("status", $p->id) ?>
                                                <select name="status" onchange="this.form.submit()"
                                                    aria-label="Status <?= aman($p->nomor) ?>"
                                                    class="cursor-pointer rounded-full border-0 py-1.5 pl-3 pr-8 text-xs font-semibold <?= STATUS_UI[$p->status] ?>">
                                                    <?php foreach (STATUS_LIST as $st): ?>
                                                        <option <?= $st === $p->status ? "selected" : "" ?>><?= $st ?></option>
                                                    <?php endforeach ?>
                                                </select>
                                            </form>
                                        </td>
                                        <td class="p-4 text-right">
                                            <form method="post"
                                                onsubmit="return confirm('Hapus pesanan <?= aman($p->nomor) ?> beserta filenya?')">
                                                <?= kunciCsrf("hapus", $p->id) ?>
                                                <button class="font-medium text-red-700 hover:underline"
                                                    aria-label="Hapus <?= aman($p->nomor) ?>">Hapus</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach ?>
                                <?php if (!$daftar): ?>
                                    <tr>
                                        <td colspan="6" class="p-10 text-center text-muted">Belum ada pesanan.</td>
                                    </tr>
                                <?php endif ?>
                            </tbody>
                        </table>
                    </div>
                </section>

                <aside class="rounded-2xl border border-garis bg-white p-5">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-bold">Riwayat aktivitas</h2>
                            <p class="text-xs text-muted"><?= $riwayat->size() ?> entri, yang terbaru di atas (LIFO)</p>
                        </div>
                        <form method="post">
                            <?= kunciCsrf("pop_log") ?>
                            <button class="btn-o !px-3 !py-1.5" <?= $riwayat->isEmpty() ? "disabled" : "" ?>>Hapus aktivitas</button>
                        </form>
                    </div>
                    <?php if ($riwayat->isEmpty()): ?>
                        <p class="py-8 text-center text-sm text-muted">Belum ada aktivitas.</p>
                    <?php else: ?>
                        <ol class="mt-4 space-y-2">
                            <?php foreach ($riwayat->dariTeratas() as $i => $log): ?>
                                <li class="rounded-lg px-3 py-2.5 <?= $i === 0 ? "bg-hl/30" : "bg-kertas/70" ?>">
                                    <div class="flex justify-between gap-2 text-sm">
                                        <span class="font-semibold"><?= aman($log["judul"]) ?><?= $i === 0 ? " (terbaru)" : "" ?></span>
                                        <span class="tabular-nums text-muted"><?= aman($log["waktu"]) ?></span>
                                    </div>
                                    <p class="text-xs text-muted"><?= aman($log["detail"]) ?></p>
                                </li>
                            <?php endforeach ?>
                        </ol>
                    <?php endif ?>
                </aside>
            </div>
        <?php endif ?>

    </main>

    <footer class="py-10 text-center text-sm text-muted">PrintEase © 2026</footer>

</body>

</html>