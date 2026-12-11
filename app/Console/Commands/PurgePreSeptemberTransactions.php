<?php

namespace App\Console\Commands;

use App\Services\TransactionPurgeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

class PurgePreSeptemberTransactions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'data:purge-transactions
        {--before=2026-09-01 : Tanggal batas (YYYY-MM-DD); transaksi di bawah tanggal ini akan dihapus}
        {--dry-run : Hanya jalankan simulasi dan tampilkan ringkasan tanpa mengubah database}
        {--backup-path= : Path tujuan file backup SQL (default: storage/app/backups/purge-backup-YYYYMMDD-His.sql)}
        {--skip-backup : Lewati backup mysqldump (tidak disarankan untuk production)}
        {--force : Lewati prompt konfirmasi interaktif}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Hapus permanen semua transaksi di bawah tanggal batas (default 2026-09-01), kecuali Pembelian & Maintenance';

    public function __construct(private TransactionPurgeService $purgeService)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $rawCutoff = (string) $this->option('before');
        $isDryRun = (bool) $this->option('dry-run');
        $skipBackup = (bool) $this->option('skip-backup');
        $force = (bool) $this->option('force');

        try {
            $cutoffDate = $this->purgeService->normalizeCutoffDate($rawCutoff);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $dbName = DB::connection()->getDatabaseName();
        $envName = app()->environment();

        $this->newLine();
        $this->info('====================================================================');
        $this->info('  PENGHAPUSAN TRANSAKSI DI BAWAH '.$cutoffDate.' (KECUALI PEMBELIAN & MAINTENANCE)');
        $this->info('====================================================================');
        $this->line("  Database    : {$dbName}");
        $this->line("  Environment : {$envName}");
        $this->line("  Tanggal Batas : < {$cutoffDate} (data >= {$cutoffDate} dipertahankan)");
        $this->line('  Mode        : '.($isDryRun ? 'DRY-RUN (Simulasi Read-Only)' : 'HARD DELETE PERMANEN'));
        $this->newLine();

        $this->info('Menganalisis database...');
        $plan = $this->purgeService->analyze($cutoffDate);

        $this->renderDeleteSummaryTable($plan['summary_counts']);
        $this->renderRecalculationSummaryTable($plan);
        $this->renderProtectedSummaryTable($plan['protected_snapshot']);

        if ($isDryRun) {
            $this->newLine();
            $this->info('[DRY-RUN SELESAI] Tidak ada data yang diubah.');
            $this->line('Untuk eksekusi permanen (dengan auto-backup SQL & konfirmasi), jalankan:');
            $this->line("  php artisan data:purge-transactions --before={$cutoffDate}");

            return self::SUCCESS;
        }

        // Konfirmasi interaktif eksplisit
        if (! $force) {
            $expectedPhrase = "HAPUS SEBELUM {$cutoffDate}";
            $this->newLine();
            $this->warn('PERINGATAN: Operasi ini bersifat HARD DELETE PERMANEN dan tidak dapat di-undo tanpa restore backup SQL.');
            $answer = trim((string) $this->ask("Ketik persis '{$expectedPhrase}' untuk melanjutkan"));

            if ($answer !== $expectedPhrase) {
                $this->warn('Konfirmasi tidak cocok. Operasi dibatalkan — tidak ada data yang diubah.');

                return self::FAILURE;
            }
        }

        // Backup SQL otomatis sebelum menghapus
        $backupFile = null;
        if (! $skipBackup) {
            $backupFile = $this->createDatabaseBackup();
            if ($backupFile === null) {
                $this->error('Backup database gagal dibuat. Eksekusi dibatalkan sebelum menyentuh database.');

                return self::FAILURE;
            }
            $this->info("Backup SQL berhasil dibuat: {$backupFile}");
        } else {
            $this->warn('Backup SQL dilewati karena flag --skip-backup aktif.');
        }

        $this->newLine();
        $this->info('Menjalankan penghapusan & rekalkulasi di dalam transaksi atomik...');

        try {
            $result = $this->purgeService->execute($cutoffDate);
        } catch (\Throwable $e) {
            $this->newLine();
            $this->error('EKSEKUSI GAGAL — Seluruh perubahan telah otomatis di-ROLLBACK.');
            $this->error('Detail: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('====================================================================');
        $this->info('  PENGHAPUSAN TRANSAKSI SELESAI ('.$result['duration_seconds'].' detik)');
        $this->info('====================================================================');

        $deletedRows = [];
        $totalDeleted = 0;
        foreach ($result['deleted_counts'] as $table => $count) {
            if ($count > 0) {
                $deletedRows[] = [$table, number_format($count, 0, ',', '.')];
                $totalDeleted += $count;
            }
        }
        $deletedRows[] = ['TOTAL BARIS TERHAPUS', number_format($totalDeleted, 0, ',', '.')];
        $this->table(['Tabel', 'Baris Dihapus'], $deletedRows);

        $recalc = $result['recalculated'];
        $this->table(
            ['Komponen Rekalkulasi', 'Jumlah'],
            [
                ['Mixed Invoices (>= '.$cutoffDate.')', $recalc['mixed_invoices']],
                ['Invoice Payment Disesuaikan (Anti Overpayment)', $recalc['adjusted_payments']],
                ['Invoice Payment Transaction Gabungan', $recalc['invoice_payment_transactions']],
                ['Mutasi Invoice Diperbarui', $recalc['updated_mutations']],
                ['Order Payment Batch Gabungan', $recalc['order_payment_batches']],
                ['Vendor Payment Batch Gabungan', $recalc['vendor_payment_batches']],
                ['Tax Deduction / Vendor Tax Deduction', $recalc['tax_deductions'].' / '.$recalc['vendor_tax_deductions']],
                ['Rekening live_mutation Disinkronkan', $recalc['live_mutations']],
            ]
        );

        $this->info('Invariant Check (Pembelian, Maintenance, Stok & 0 Orphan): PASS');
        if ($backupFile !== null) {
            $this->line("File Backup SQL: {$backupFile}");
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $summaryCounts
     */
    private function renderDeleteSummaryTable(array $summaryCounts): void
    {
        $this->info('1. Ringkasan Data yang Akan Dihapus Permanen:');
        $rows = [];
        $total = 0;

        foreach ($summaryCounts as $table => $count) {
            if ($count > 0) {
                $rows[] = [$table, number_format($count, 0, ',', '.')];
                $total += $count;
            }
        }

        if (empty($rows)) {
            $rows[] = ['(Tidak ada data di bawah tanggal batas)', '0'];
        } else {
            $rows[] = ['TOTAL ESTIMASI DIHAPUS', number_format($total, 0, ',', '.')];
        }

        $this->table(['Tabel', 'Jumlah Baris'], $rows);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function renderRecalculationSummaryTable(array $plan): void
    {
        $r = $plan['recalculations'];
        $emptyPostCount = count($plan['deletes']['invoice_empty_post_cutoff_codes']);

        $this->info('2. Ringkasan Transaksi Lintas Batas (>= '.$plan['cutoff_date'].'):');
        $this->table(
            ['Kategori', 'Jumlah', 'Tindakan'],
            [
                ['Invoice >= batas berisi 100% order lama', $emptyPostCount, 'Dihapus penuh (kosong setelah order lama dihapus)'],
                ['Invoice campuran (order lama + baru)', count($r['mixed_invoice_codes']), 'Hapus detail lama, rekalkulasi nominal & sesuaikan bayar'],
                ['Invoice Payment Transaction gabungan', count($r['invoice_payment_transaction_codes']), 'Rekalkulasi amount/totalClaim & update mutasi bank'],
                ['Order Payment Batch (DPB) gabungan', count($r['order_payment_batch_codes']), 'Rekalkulasi amount, order_count & nota_count'],
                ['Vendor Payment Batch (FVB) gabungan', count($r['vendor_payment_batch_codes']), 'Rekalkulasi amount, order_count & nota_count'],
                ['Rekening live_mutation', $r['live_mutation_count'], 'Hitung ulang debit, credit & balance dari SUM(mutation)'],
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function renderProtectedSummaryTable(array $snapshot): void
    {
        $this->info('3. Snapshot Modul DILINDUNGI 100% (TIDAK Disentuh):');
        $rows = [];
        foreach ($snapshot['tables'] as $table => $count) {
            $rows[] = [$table, number_format($count, 0, ',', '.'), 'Dilindungi (Invariant Guard)'];
        }
        $rows[] = [
            'mutation (Pembelian / FTT250306114138 Out)',
            number_format($snapshot['purchase_mutations_count'], 0, ',', '.').' baris (Rp '.number_format($snapshot['purchase_mutations_nominal'], 0, ',', '.').')',
            'Dilindungi (Invariant Guard)',
        ];

        $this->table(['Tabel / Modul', 'Kondisi Saat Ini', 'Status'], $rows);
    }

    /**
     * Buat backup dump SQL via mysqldump sebelum penghapusan permanen.
     */
    private function createDatabaseBackup(): ?string
    {
        $connectionName = DB::getDefaultConnection();
        $config = config("database.connections.{$connectionName}", []);
        $driver = (string) ($config['driver'] ?? '');

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            $this->warn("Driver database '{$driver}' tidak mendukung mysqldump otomatis.");

            return null;
        }

        $customPath = trim((string) ($this->option('backup-path') ?? ''));
        $backupPath = $customPath !== ''
            ? $customPath
            : storage_path('app/backups/purge-backup-'.now()->format('Ymd-His').'.sql');

        $directory = dirname($backupPath);
        if (! File::isDirectory($directory)) {
            File::makeDirectory($directory, 0755, true);
        }

        $mysqldumpBin = $this->resolveMysqldumpBinary();
        if ($mysqldumpBin === null) {
            $this->error('Binary mysqldump tidak ditemukan di PATH maupun lokasi standar.');

            return null;
        }

        $host = (string) ($config['host'] ?? '127.0.0.1');
        $port = (string) ($config['port'] ?? '3306');
        $database = (string) ($config['database'] ?? '');
        $username = (string) ($config['username'] ?? '');
        $password = (string) ($config['password'] ?? '');
        $socket = (string) ($config['unix_socket'] ?? '');

        $cmd = [
            $mysqldumpBin,
            '--single-transaction',
            '--routines',
            '--triggers',
            '--quick',
            '--default-character-set=utf8mb4',
            '--user='.$username,
        ];

        if ($socket !== '') {
            $cmd[] = '--socket='.$socket;
        } else {
            $cmd[] = '--host='.$host;
            $cmd[] = '--port='.$port;
        }

        $cmd[] = '--result-file='.$backupPath;
        $cmd[] = $database;

        $env = array_merge($_ENV, [
            'MYSQL_PWD' => $password,
        ]);

        $this->info("Membuat backup SQL ke: {$backupPath} ...");

        $process = new Process($cmd, null, $env, null, 600);
        $process->run();

        if (! $process->isSuccessful()) {
            $this->error('mysqldump error: '.trim($process->getErrorOutput() ?: $process->getOutput()));
            if (File::exists($backupPath)) {
                File::delete($backupPath);
            }

            return null;
        }

        if (! File::exists($backupPath) || File::size($backupPath) === 0) {
            $this->error('File backup SQL kosong atau tidak ditemukan.');

            return null;
        }

        return $backupPath;
    }

    /**
     * Temukan path binary mysqldump di PATH atau lokasi umum macOS/Linux.
     */
    private function resolveMysqldumpBinary(): ?string
    {
        $candidates = [
            'mysqldump',
            '/opt/homebrew/bin/mysqldump',
            '/opt/homebrew/opt/mysql-client/bin/mysqldump',
            '/usr/local/bin/mysqldump',
            '/usr/local/mysql/bin/mysqldump',
            '/usr/bin/mysqldump',
            '/Applications/XAMPP/xamppfiles/bin/mysqldump',
            '/Applications/MAMP/Library/bin/mysqldump',
            '/Users/Shared/DBngin/mysql/8.0.33/bin/mysqldump',
        ];

        foreach ($candidates as $bin) {
            if ($bin === 'mysqldump') {
                $check = new Process(['which', 'mysqldump']);
                $check->run();
                $resolved = trim($check->getOutput());
                if ($check->isSuccessful() && $resolved !== '' && is_executable($resolved)) {
                    return $resolved;
                }

                continue;
            }

            if (is_executable($bin)) {
                return $bin;
            }
        }

        // Cari juga di Herd / DBngin jika ada di macOS
        foreach (glob('/Users/Shared/DBngin/mysql/*/bin/mysqldump') ?: [] as $globBin) {
            if (is_executable($globBin)) {
                return $globBin;
            }
        }

        return null;
    }
}
