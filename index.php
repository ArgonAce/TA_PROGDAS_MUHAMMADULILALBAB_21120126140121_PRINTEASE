<?php
session_set_cookie_params(["httponly" => true, "samesite" => "Lax"]); //buat mengurangi risiko pencurian cookie lewat xss, dan risiko CSRF
session_start();
date_default_timezone_set("Asia/Jakarta");
$_SESSION["csrf"] ??= bin2hex(random_bytes(16)); //buat nyimpen token CSRF

// buat membuat folder dan nyimpen data
const FILE_ORDERS = __DIR__ . "/data/orders.json";
const FILE_LOGS = __DIR__ . "/data/logs.json";
const DIR_UPLOADS = __DIR__ . "/uploads";
const MAX_UPLOAD = 10 * 1024 * 1024; // int, 10 MB

const ADMIN_USER = "admin";
const ADMIN_PASS = "admin123";

const EKSTENSI_IZIN = ["pdf", "doc", "docx", "ppt", "pptx", "txt"];

// Tarif: [label, nilai, keterangan]. Satu sumber untuk PHP dan kalkulator JS.
const TARIF_UKURAN = ["A4" => ["A4 Standar", 1, "210 × 297 mm"], "F4" => ["F4 Folio", 2, "215 × 330 mm, harga ×2"], "A3" => ["A3 Poster", 3, "297 × 420 mm, harga ×3"]];
const TARIF_WARNA = ["hitam" => ["Hitam putih", 500, "Rp 500 / halaman"], "warna" => ["Berwarna", 1000, "Rp 1.000 / halaman"]];
const TARIF_JILID = ["tanpa" => ["Tanpa jilid", 0, "Gratis"], "lakban" => ["Jilid lakban", 3000, "Rp 3.000 / salinan"], "spiral" => ["Jilid spiral", 7000, "Rp 7.000 / salinan"]];
const STATUS_LIST = ["Menunggu", "Diproses", "Siap Diambil", "Diambil"];
const STATUS_UI = ["Menunggu" => "bg-amber-100 text-amber-900", "Diproses" => "bg-blue-100 text-blue-900", "Siap Diambil" => "bg-emerald-100 text-emerald-900", "Diambil" => "bg-slate-200 text-slate-700"];

foreach ([dirname(FILE_ORDERS), DIR_UPLOADS] as $folder) {
    is_dir($folder) || mkdir($folder, 0755, true);
    is_file("$folder/.htaccess") || file_put_contents("$folder/.htaccess", "Require all denied\n");
}

// abstract
abstract class PesananCetak
{
    // Enkapsulasi: semua properti private (promosi konstruktor), dibaca lewat __get, status diubah lewat setStatus().
    public function __construct(
        private string $id,
        private string $nomor,
        private string $nama,
        private string $nim,
        private string $ukuran,
        private int $halaman,
        private int $salinan,
        private string $file,
        private string $nama_file,
        private string $tanggal,
        private string $jilid = "tanpa",
        private string $catatan = "",
        private string $status = "Menunggu",
        mixed ...$abaikan
    ) {
        if (!in_array($this->status, STATUS_LIST, true))
            $this->status = "Menunggu";
    }

    public function __get(string $nama): mixed
    {
        return $this->$nama;
    }

    public function setStatus(string $status): void
    {
        if (in_array($status, STATUS_LIST, true))
            $this->status = $status;
    }

    // polymorphism
    abstract public function kodeWarna(): string;
    public function tarifPerHalaman(): int
    {
        return TARIF_WARNA[$this->kodeWarna()][1];
    }
    public function jenisCetak(): string
    {
        return TARIF_WARNA[$this->kodeWarna()][0];
    }

    public function hitungTotal(): int
    {
        $pengali = TARIF_UKURAN[$this->ukuran][1] ?? 1;
        return $this->halaman * $this->salinan * $this->tarifPerHalaman() * $pengali
            + $this->salinan * (TARIF_JILID[$this->jilid][1] ?? 0);
    }

    public function ringkasan(): string
    {
        $jilid = $this->jilid === "tanpa" ? "" : ", " . strtolower(TARIF_JILID[$this->jilid][0]);
        return "$this->ukuran, " . strtolower($this->jenisCetak()) . ", $this->halaman halaman × $this->salinan salinan$jilid";
    }

    public function biayaPerLembar(): float
    {
        return $this->hitungTotal() / max(1, $this->halaman * $this->salinan);
    }

    // switch case
    public function pesanStatus(): string
    {
        switch ($this->status) {
            case "Menunggu":
                return "Pesananmu menunggu giliran dicetak.";
            case "Diproses":
                return "Dokumenmu sedang dicetak.";
            case "Siap Diambil":
                return "Sudah selesai. Ambil di loket dan bayar di sana.";
            default:
                return "Pesanan sudah diambil.";
        }
    }

    public function label(): string
    {
        return "$this->nomor ($this->nama)";
    }

    public function toArray(): array
    {
        return get_object_vars($this) + ["warna" => $this->kodeWarna(), "total" => $this->hitungTotal()];
    }

    // Factory: memilih subclass dari data tersimpan.
    public static function dariArray(array $d): self
    {
        return ($d["warna"] ?? "hitam") === "warna" ? new CetakBerwarna(...$d) : new CetakHitamPutih(...$d);
    }
}

// Inheritance
class CetakHitamPutih extends PesananCetak
{
    public function kodeWarna(): string
    {
        return "hitam";
    }
}
class CetakBerwarna extends PesananCetak
{
    public function kodeWarna(): string
    {
        return "warna";
    }
    public function label(): string
    {
        return parent::label() . ", cetak warna";
    }
}
// Interface buat queue dan stack
interface StrukturData
{
    public function isEmpty(): bool;
    public function size(): int;
}
class AntreanCetakQueue implements StrukturData
{
    private array $items = [];
    public function enqueue(PesananCetak $p): void
    {
        $this->items[] = $p;
    }
    public function dequeue(): ?PesananCetak
    {
        return array_shift($this->items);
    }
    public function peek(): ?PesananCetak
    {
        return $this->items[0] ?? null;
    }
    public function size(): int
    {
        return count($this->items);
    }
    public function isEmpty(): bool
    {
        return !$this->items;
    }
}

class RiwayatAktivitasStack implements StrukturData
{
    public function __construct(private array $items = [], private int $kapasitas = 20)
    {
    }
    public function push(string $judul, string $detail): void
    {
        $this->items[] = ["waktu" => date("H:i"), "judul" => $judul, "detail" => $detail];
        while (count($this->items) > $this->kapasitas)
            array_shift($this->items);
    }
    public function pop(): ?array
    {
        return array_pop($this->items);
    }
    public function isEmpty(): bool
    {
        return !$this->items;
    }
    public function size(): int
    {
        return count($this->items);
    }
    public function dariTeratas(): array
    {
        return array_reverse($this->items);
    }
    public function toArray(): array
    {
        return $this->items;
    }
}

// buat penyimpanan
function aman($teks): string
{
    return htmlspecialchars((string) $teks, ENT_QUOTES, "UTF-8");
}
function rupiah(int $n): string
{
    return "Rp " . number_format($n, 0, ",", ".");
}
function bacaJson(string $path): array
{
    return json_decode((string) @file_get_contents($path), true) ?: [];
}

// buat simpen data pembeli biar ga saling timpa
function ubahJson(string $path, callable $fn): void
{
    $fp = fopen($path, "c+");
    flock($fp, LOCK_EX);
    $baru = $fn(json_decode(stream_get_contents($fp), true) ?: []);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($baru, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fclose($fp);
}

function semuaPesanan(): array
{
    return array_map([PesananCetak::class, "dariArray"], bacaJson(FILE_ORDERS));
}
function cari(string $id): ?PesananCetak
{
    foreach (semuaPesanan() as $p)
        if ($p->id === $id)
            return $p;
    return null;
}

function ubahPesanan(callable $fn): void
{
    ubahJson(FILE_ORDERS, fn(array $d) => array_map(fn($p) => $p->toArray(), $fn(array_map([PesananCetak::class, "dariArray"], $d))));
}

function ubahLog(callable $fn): void
{
    ubahJson(FILE_LOGS, function (array $d) use ($fn): array {
        $s = new RiwayatAktivitasStack($d);
        $fn($s);
        return $s->toArray();
    });
}
function catatLog(string $judul, string $detail): void
{
    ubahLog(fn($s) => $s->push($judul, $detail));
}

// Field tersembunyi token CSRF, aksi, id, dan filter halaman.
function kunciCsrf(string $aksi, string $id = ""): string
{
    return "<input type='hidden' name='csrf' value='{$_SESSION["csrf"]}'><input type='hidden' name='aksi' value='$aksi'>"
        . "<input type='hidden' name='id' value='" . aman($id) . "'><input type='hidden' name='qs' value='" . aman($_SERVER["QUERY_STRING"] ?? "") . "'>";
}

function kembali(string $url, ?string $pesan = null, string $tipe = "ok"): never
{
    if ($pesan !== null)
        $_SESSION["flash"] = [$tipe, $pesan];
    header("Location: $url");
    exit;
}

function renderRadioCard(string $nama, array $opsi, string $terpilih): void
{
    foreach ($opsi as $kode => [$label, , $ket]) {
        $cek = $kode === $terpilih ? " checked" : "";
        echo "<label class='cursor-pointer'><input type='radio' name='$nama' value='$kode' class='peer sr-only'$cek>"
            . "<span class='opt'><span class='block text-sm font-semibold'>$label</span><span class='block text-xs text-muted'>$ket</span></span></label>";
    }
}

// Pengujian mandiri: buka index.php?selftest
function jalankanSelfTest(): never
{
    $buat = fn(string $uk, string $wr, string $jl, int $h, int $s) => PesananCetak::dariArray([
        "id" => "t",
        "nomor" => "T-$h",
        "nama" => "Uji",
        "nim" => "1",
        "ukuran" => $uk,
        "warna" => $wr,
        "jilid" => $jl,
        "halaman" => $h,
        "salinan" => $s,
        "file" => "a.pdf",
        "nama_file" => "a.pdf",
        "tanggal" => "",
    ]);
    [$a, $b] = [$buat("A4", "hitam", "lakban", 10, 2), $buat("A3", "warna", "tanpa", 5, 1)];
    $q = new AntreanCetakQueue();
    $q->enqueue($a);
    $q->enqueue($b);
    $s = new RiwayatAktivitasStack();
    $s->push("satu", "");
    $s->push("dua", "");
    $k = new RiwayatAktivitasStack([], 2);
    foreach (["a", "b", "c"] as $x)
        $k->push($x, "");
    header("Content-Type: text/plain; charset=UTF-8");
    foreach ([
        "Polimorfisme: A4 hitam putih + jilid lakban = Rp 16.000" => $a instanceof CetakHitamPutih && $a->hitungTotal() === 16000,
        "Polimorfisme: A3 berwarna = Rp 15.000" => $b instanceof CetakBerwarna && $b->hitungTotal() === 15000,
        "Queue FIFO: masuk pertama keluar pertama" => $q->dequeue()?->nomor === "T-10",
        "Stack LIFO: masuk terakhir keluar pertama" => $s->pop()["judul"] === "dua",
        "Stack kapasitas 2 (while): tiga push menyisakan 2 entri" => $k->size() === 2,
        "Float: biaya per lembar = 800.0" => $a->biayaPerLembar() === 800.0,
        "Override parent::: label berwarna menambah keterangan" => str_contains($b->label(), "cetak warna") && !str_contains($a->label(), "cetak warna"),
    ] as $nama => $lulus)
        echo ($lulus ? "LULUS  " : "GAGAL  ") . "$nama\n";
    exit;
}
if (isset($_GET["selftest"]))
    jalankanSelfTest();

// request
$isAdmin = !empty($_SESSION["admin"]);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!hash_equals($_SESSION["csrf"], (string) ($_POST["csrf"] ?? ""))) {
        kembali("index.php", "Sesi formulir kedaluwarsa. Silakan ulangi.", "err");
    }
    $aksi = (string) ($_POST["aksi"] ?? "");
    $id = (string) ($_POST["id"] ?? "");

    if ($aksi === "login") {
        if (hash_equals(ADMIN_USER, (string) ($_POST["user"] ?? "")) && hash_equals(ADMIN_PASS, (string) ($_POST["pass"] ?? ""))) {
            session_regenerate_id(true);
            $_SESSION["admin"] = true;
            catatLog("Operator masuk", "Konsol dibuka");
            kembali("index.php?admin");
        }
        kembali("index.php?admin", "Username atau password tidak cocok.", "err");
    }

    if ($aksi === "logout") {
        unset($_SESSION["admin"]);
        session_regenerate_id(true);
        kembali("index.php");
    }

    if ($aksi === "pesan") {
        $in = fn(string $k): string => trim((string) ($_POST[$k] ?? ""));
        $nama = mb_substr($in("nama"), 0, 80);
        $nim = mb_substr($in("nim"), 0, 30);
        [$uk, $wr, $jl] = [$in("ukuran"), $in("warna"), $in("jilid")];
        [$hal, $sal] = [(int) $in("halaman"), (int) $in("salinan")];
        $berkas = $_FILES["dokumen"] ?? ["error" => UPLOAD_ERR_NO_FILE];
        $ext = strtolower(pathinfo($berkas["name"] ?? "", PATHINFO_EXTENSION));

        $err = match (true) {
            $nama === "" || $nim === "" => "Nama dan NIM wajib diisi.",
            !array_key_exists($uk, TARIF_UKURAN) || !array_key_exists($wr, TARIF_WARNA) || !array_key_exists($jl, TARIF_JILID) => "Spesifikasi cetakan tidak valid.",
            $hal < 1 || $hal > 500 || $sal < 1 || $sal > 100 => "Halaman harus 1–500 dan salinan 1–100.",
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
            "nim" => $nim,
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
        kembali("index.php?nomor=" . urlencode($nomor) . "&nim=" . urlencode($nim) . "#panel-lacak", "Pesanan masuk antrean. Simpan kode $nomor.");
    }

    // Dequeue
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
            kembali("index.php?admin", "Mulai diproses: {$diproses->label()}.");
        }
        kembali("index.php?admin", "Tidak ada pesanan yang menunggu.", "err");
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

    // Pop
    if ($isAdmin && $aksi === "pop_log") {
        $log = null;
        ubahLog(function (RiwayatAktivitasStack $s) use (&$log): void {
            $log = $s->pop();
        });
        kembali("index.php?admin", $log ? "Log “{$log['judul']}” dihapus dari riwayat." : "Riwayat sudah kosong.", $log ? "ok" : "err");
    }

    kembali("index.php?" . ($_POST["qs"] ?? ""));
}

// unduh dokumen hanya admin
if ($isAdmin && isset($_GET["unduh"]) && ($p = cari((string) $_GET["unduh"])) && is_file($path = DIR_UPLOADS . "/" . basename($p->file))) {
    header("X-Content-Type-Options: nosniff");
    header("Content-Type: application/octet-stream");
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($p->nama_file));
    header("Content-Length: " . filesize($path));
    readfile($path);
    exit;
}

// data untuk tampilan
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

$halAdmin = isset($_GET["admin"]);
[$flashTipe, $flashPesan] = $_SESSION["flash"] ?? [null, null];
unset($_SESSION["flash"]);

// lacak pesanan
$sedangLacak = isset($_GET["nomor"]);
$hasil = null;
foreach ($semua as $p) {
    if ($sedangLacak && strcasecmp($p->nomor, trim((string) $_GET["nomor"])) === 0 && strcasecmp($p->nim, trim((string) ($_GET["nim"] ?? ""))) === 0)
        $hasil = $p;
}

$filter = (string) ($_GET["s"] ?? "");
$kata = strtolower(trim((string) ($_GET["q"] ?? "")));
$daftar = array_filter($semua, fn($p) => ($filter === "" || $p->status === $filter) && str_contains(strtolower("$p->nomor $p->nama $p->nim"), $kata));

require __DIR__ . "/tampilan.php";