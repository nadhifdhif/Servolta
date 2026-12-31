<?php

namespace Tests\Unit;

use App\Support\FaqImportAnalyzer;
use App\Support\SpreadsheetException;
use App\Support\SpreadsheetReader;
use App\Support\UploadGuard;
use PHPUnit\Framework\TestCase;
use Tests\Support\XlsxBuilder;
use ZipArchive;

class UploadGuardTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function tmp(string $content, string $suffix = '.csv'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ug').$suffix;
        file_put_contents($path, $content);

        return $this->files[] = $path;
    }

    private function valid(): string
    {
        return $this->files[] = XlsxBuilder::make([['SKU', 'Nama Produk'], ['A-1', 'Produk']]);
    }

    // ----------------------------------------------------------------- nama

    public function test_only_xlsx_and_csv_names_pass_whatever_the_case(): void
    {
        foreach (['data.xlsx', 'DATA.XLSX', 'SKU 20.11.2026.csv', 'Daftar_FAQ.Csv', 'C:\\Users\\HP\\Downloads\\faq.xlsx'] as $name) {
            $this->assertNull(UploadGuard::inspectName($name), $name);
        }
    }

    public function test_script_and_other_extensions_are_rejected(): void
    {
        foreach (['shell.php', 'run.py', 'a.sh', 'a.exe', 'page.html', 'data.xls', 'data.xlsm', 'data.txt', 'data.csv.php', 'data.xlsx.exe', 'noext', '.htaccess', 'data.csv '] as $name) {
            $this->assertNotNull(UploadGuard::inspectName($name), $name);
        }
    }

    public function test_hidden_script_extension_in_the_middle_of_the_name_is_rejected(): void
    {
        foreach (['data.php.csv', 'data.py.xlsx', 'data.PHP.csv', 'a.phtml.csv', 'a.exe.xlsx'] as $name) {
            $this->assertStringContainsString('mencurigakan', (string) UploadGuard::inspectName($name), $name);
        }
    }

    public function test_control_characters_and_nul_in_the_name_are_rejected(): void
    {
        $this->assertSame('Nama berkas tidak valid.', UploadGuard::inspectName("data.php\0.csv"));
        $this->assertSame('Nama berkas tidak valid.', UploadGuard::inspectName("data\n.csv"));
        $this->assertSame('Nama berkas tidak valid.', UploadGuard::inspectName(''));
        $this->assertSame('Nama berkas tidak valid.', UploadGuard::inspectName(str_repeat('a', 300).'.csv'));
    }

    // ----------------------------------------------------------------- xlsx

    public function test_a_real_xlsx_passes(): void
    {
        $this->assertNull(UploadGuard::inspect($this->valid(), 'sku.xlsx'));
    }

    public function test_files_renamed_to_xlsx_are_rejected(): void
    {
        $fakes = [
            '<?php system($_GET["c"]);' => 'skrip php',
            "#!/usr/bin/env python3\nimport os\n" => 'skrip python',
            "SKU,Nama Produk\nA-1,Produk\n" => 'csv teks',
            '' => 'kosong',
            "%PDF-1.7\n1 0 obj" => 'pdf',
            "\x89PNG\r\n\x1a\n" => 'png',
        ];
        foreach ($fakes as $content => $label) {
            $this->assertStringContainsString('bukan .xlsx', (string) UploadGuard::inspect($this->tmp((string) $content, '.xlsx'), 'x.xlsx'), $label);
        }
    }

    public function test_a_script_glued_in_front_of_a_real_zip_is_rejected(): void
    {
        // Polyglot: kepala skrip + isi zip. ZipArchive bisa membukanya, tetapi berkas Excel asli selalu
        // berawalan tanda zip, jadi ini bukan .xlsx yang sah.
        $path = $this->tmp('<?php echo 1; ?>'.file_get_contents($this->valid()), '.xlsx');

        $this->assertStringContainsString('bukan .xlsx', (string) UploadGuard::inspect($path, 'sku.xlsx'));
    }

    public function test_a_zip_with_php_or_python_inside_is_rejected(): void
    {
        foreach (['shell.php', 'xl/evil.php', 'x/run.py', 'a/b/c.sh', 'tool.exe'] as $entry) {
            $path = $this->valid();
            $zip = new ZipArchive;
            $zip->open($path);
            $zip->addFromString($entry, '<?php echo 1;');
            $zip->close();

            $this->assertStringContainsString('tidak diizinkan', (string) UploadGuard::inspect($path, 'sku.xlsx'), $entry);
        }
    }

    public function test_zip_slip_paths_are_rejected(): void
    {
        $path = $this->valid();
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('../../etc/passwd', 'x');
        $zip->close();

        $this->assertStringContainsString('jalur', (string) UploadGuard::inspect($path, 'sku.xlsx'));
    }

    public function test_images_and_binary_parts_inside_a_real_workbook_are_fine(): void
    {
        $path = $this->valid();
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/media/image1.png', "\x89PNG\r\n\x1a\n");
        $zip->addFromString('xl/media/image2.svg', '<svg/>');
        $zip->addFromString('xl/printerSettings/printerSettings1.bin', "\0\1\2");
        $zip->close();

        $this->assertNull(UploadGuard::inspect($path, 'sku.xlsx'));
    }

    // ------------------------------------------------------------------ csv

    public function test_real_csv_in_common_encodings_passes(): void
    {
        $csv = "SKU,Nama Produk\nA-1,Kabel \"USB\" 2m\nA-2,Lampu\n";
        $samples = [
            'utf8' => $csv,
            'utf8 bom' => "\xEF\xBB\xBF".$csv,
            'windows-1252' => mb_convert_encoding("SKU;Nama\nA-1;Café – “baru”\n", 'Windows-1252', 'UTF-8'),
            'utf16le' => "\xFF\xFE".mb_convert_encoding($csv, 'UTF-16LE', 'UTF-8'),
            'tab' => "SKU\tNama\nA-1\tProduk\n",
            'kosong' => '',
        ];
        foreach ($samples as $label => $content) {
            $this->assertNull(UploadGuard::inspect($this->tmp($content), 'data.csv'), $label);
        }
    }

    public function test_csv_values_that_look_like_formulas_or_codes_are_not_a_reason_to_reject(): void
    {
        // Berkas hanya dibaca (nilai sel), tidak dijalankan atau diekspor lagi; "=1+1" tetap teks.
        $this->assertNull(UploadGuard::inspect($this->tmp("SKU,Nama\nMZ-0001,=1+1\nGIF-1,+SUM(A1)\n"), 'data.csv'));
    }

    public function test_binary_files_renamed_to_csv_are_rejected(): void
    {
        $fakes = [
            "PK\x03\x04\x14\x00" => 'zip/xlsx',
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" => 'xls lama',
            "%PDF-1.4\n" => 'pdf',
            "\x89PNG\r\n\x1a\n" => 'png',
            "GIF89a\x01\x00" => 'gif',
            "\xFF\xD8\xFF\xE0\x00\x10JFIF" => 'jpeg',
            "\x7FELF\x02\x01\x01" => 'elf',
            "MZ\x90\x00\x03\x00\x00\x00" => 'exe',
            "\x1F\x8B\x08\x00" => 'gzip',
            "SQLite format 3\0" => 'sqlite',
            "SKU,Nama\n".str_repeat("\x00\x01\x02\x03", 50) => 'biner di tengah',
        ];
        foreach ($fakes as $content => $label) {
            $this->assertNotNull(UploadGuard::inspect($this->tmp((string) $content), 'data.csv'), $label);
        }
    }

    public function test_a_single_nul_byte_marks_a_csv_as_binary(): void
    {
        $this->assertStringContainsString('biner', (string) UploadGuard::inspect($this->tmp("SKU,Nama\nA-1,Pro\0duk\n"), 'data.csv'));
    }

    public function test_scripts_and_markup_renamed_to_csv_are_rejected(): void
    {
        $fakes = [
            "<?php\nsystem(\$_GET['c']);" => 'php',
            '<?= `ls` ?>' => 'php short echo',
            "  \n<?php echo 1;" => 'php setelah spasi',
            "\xEF\xBB\xBF<?php echo 1;" => 'php dengan bom',
            "#!/usr/bin/env python3\nimport os\nos.system('id')\n" => 'python shebang',
            "#!/bin/sh\nrm -rf /\n" => 'shell',
            '<html><script>alert(1)</script></html>' => 'html',
            '<script>alert(1)</script>' => 'script',
            '<svg onload=alert(1)>' => 'svg',
            '<?xml version="1.0"?><x/>' => 'xml',
        ];
        foreach ($fakes as $content => $label) {
            $this->assertStringContainsString('bukan CSV', (string) UploadGuard::inspect($this->tmp((string) $content), 'data.csv'), $label);
        }
    }

    public function test_python_without_a_shebang_cannot_get_through_the_import(): void
    {
        // Teks Python polos kadang dikenali libmagic sebagai teks biasa, jadi lolos UploadGuard. Pembaca +
        // pemeriksa kolom menolaknya: tidak ada kolom SKU/QUESTION/ANSWER. Tidak ada yang tersimpan/dijalankan.
        $path = $this->tmp("import os\nimport subprocess\n\ndef run(cmd):\n    return subprocess.check_output(cmd, shell=True)\n\nprint(run('id'))\n");

        $this->expectException(SpreadsheetException::class);
        FaqImportAnalyzer::detectColumns(SpreadsheetReader::read($path, 'csv'));
    }

    // ---------------------------------------------------------- pembaca

    public function test_the_reader_applies_the_same_content_check_for_every_caller(): void
    {
        foreach ([['<?php echo 1;', 'csv'], ["PK\x03\x04junk", 'csv'], ['<?php echo 1;', 'xlsx'], ["SKU,Nama\nA,B\n", 'xlsx']] as [$content, $ext]) {
            try {
                SpreadsheetReader::read($this->tmp($content, '.'.$ext), $ext);
                $this->fail("Pembaca menerima isi palsu untuk .$ext: $content");
            } catch (SpreadsheetException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_extensions_other_than_xlsx_and_csv_are_not_read_at_all(): void
    {
        foreach (['php', 'py', 'exe', 'xls', 'html'] as $ext) {
            try {
                SpreadsheetReader::read($this->tmp("SKU,Nama\nA,B\n", '.'.$ext), $ext);
                $this->fail("Pembaca menerima .$ext");
            } catch (SpreadsheetException $e) {
                $this->assertStringContainsString('tidak didukung', $e->getMessage());
            }
        }
    }
}
