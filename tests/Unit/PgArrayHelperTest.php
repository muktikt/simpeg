<?php

namespace Tests\Unit;

use App\Support\PgArrayHelper;
use PHPUnit\Framework\TestCase;

class PgArrayHelperTest extends TestCase
{
    public function test_parse_pg_array_preserves_commas_inside_quoted_data_uris(): void
    {
        $pg = '{"data:image/jpeg;base64,iVBORw0KGgoAAAANSUhEUgAA","data:application/pdf;name=1711179_1795581885735.pdf;base64,JVBERi0xLjQK"}';

        $parsed = PgArrayHelper::parse($pg);

        $this->assertCount(2, $parsed);
        $this->assertSame('data:image/jpeg;base64,iVBORw0KGgoAAAANSUhEUgAA', $parsed[0]);
        $this->assertSame('data:application/pdf;name=1711179_1795581885735.pdf;base64,JVBERi0xLjQK', $parsed[1]);
    }

    public function test_parse_handles_unquoted_items_and_nulls(): void
    {
        $pg = '{https://example.com/a.jpg,NULL,"/storage/pengaduan_bukti/b,1.jpg"}';

        $parsed = PgArrayHelper::parse($pg);

        $this->assertSame([
            'https://example.com/a.jpg',
            '/storage/pengaduan_bukti/b,1.jpg',
        ], $parsed);
    }

    public function test_parse_restitches_legacy_split_data_uri(): void
    {
        $legacy = ['data:image/jpeg;base64', 'iVBORw0KGgoAAAANSUhEUgAA=='];

        $parsed = PgArrayHelper::parse($legacy);

        $this->assertCount(1, $parsed);
        $this->assertSame('data:image/jpeg;base64,iVBORw0KGgoAAAANSUhEUgAA==', $parsed[0]);
    }

    public function test_encode_produces_valid_pg_array_literal(): void
    {
        $encoded = PgArrayHelper::encode([
            'data:image/jpeg;base64,abc==',
            'data:application/pdf;name=a.pdf;base64,xyz==',
        ]);

        $this->assertSame(
            '{"data:image/jpeg;base64,abc==","data:application/pdf;name=a.pdf;base64,xyz=="}',
            $encoded
        );
        $this->assertNull(PgArrayHelper::encode([]));
    }

    public function test_extract_filename_and_is_image_for_data_uris(): void
    {
        $pdfUri = 'data:application/pdf;name=1711179_1795581885735.pdf;base64,JVBERi0xLjQK';
        $imgUri = 'data:image/jpeg;base64,iVBORw0KGgo=';

        $this->assertSame('1711179_1795581885735.pdf', PgArrayHelper::extractFileName($pdfUri));
        $this->assertFalse(PgArrayHelper::isImageUrl($pdfUri));
        $this->assertTrue(PgArrayHelper::isImageUrl($imgUri));
        $this->assertSame('Foto_1.jpg', PgArrayHelper::extractFileName($imgUri, 'Foto_1'));
    }

    public function test_extract_document_preview_text_for_docx_xlsx_and_text_data_uris(): void
    {
        $docxXml = '<w:document><w:body>'
            . '<w:p><w:r><w:t>Isi Dokumen Investigasi</w:t></w:r></w:p>'
            . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Temuan Utama</w:t></w:r></w:p></w:tc>'
            . '<w:tc><w:p><w:r><w:t>Sesuai Prosedur</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            . '</w:body></w:document>';
        $docxBytes = $this->buildMinimalZip([
            'word/document.xml' => $docxXml,
        ], deflate: true);
        $docxUri = 'data:application/vnd.openxmlformats-officedocument.wordprocessingml.document;name=bukti_laporan.docx;base64,' . base64_encode($docxBytes);

        $this->assertSame('docx', PgArrayHelper::inferAttachmentKind($docxUri));
        $docxPreview = PgArrayHelper::extractDocumentPreviewText($docxUri);
        $this->assertNotNull($docxPreview);
        $this->assertStringContainsString('Isi Dokumen Investigasi', $docxPreview);
        $this->assertStringContainsString('Temuan Utama | Sesuai Prosedur', $docxPreview);

        $xlsxBytes = $this->buildMinimalZip([
            'xl/sharedStrings.xml' => '<sst><si><t>Kolom A</t></si><si><t>Kolom B</t></si></sst>',
            'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row></sheetData></worksheet>',
        ]);
        $xlsxUri = 'data:application/vnd.openxmlformats-officedocument.spreadsheetml.sheet;name=rekap.xlsx;base64,' . base64_encode($xlsxBytes);

        $this->assertSame('xlsx', PgArrayHelper::inferAttachmentKind($xlsxUri));
        $xlsxPreview = PgArrayHelper::extractDocumentPreviewText($xlsxUri);
        $this->assertSame('Kolom A | Kolom B', $xlsxPreview);

        $txtUri = 'data:text/plain;name=catatan.txt;base64,' . base64_encode("Baris 1\nBaris 2");
        $this->assertSame('text', PgArrayHelper::inferAttachmentKind($txtUri));
        $this->assertSame("Baris 1\nBaris 2", PgArrayHelper::extractDocumentPreviewText($txtUri));
    }

    private function buildMinimalZip(array $entries, bool $deflate = false): string
    {
        $localData = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        foreach ($entries as $name => $content) {
            $uncompSize = strlen($content);
            $crc = crc32($content);
            if ($deflate && function_exists('gzdeflate')) {
                $method = 8;
                $compressed = gzdeflate($content);
            } else {
                $method = 0;
                $compressed = $content;
            }
            $compSize = strlen($compressed);
            $nameLen = strlen($name);

            $localHeader = "\x50\x4b\x03\x04"
                . pack('vvvvvVVVvv', 20, 0, $method, 0, 0, $crc, $compSize, $uncompSize, $nameLen, 0)
                . $name
                . $compressed;

            $centralHeader = "\x50\x4b\x01\x02"
                . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, $method, 0, 0, $crc, $compSize, $uncompSize, $nameLen, 0, 0, 0, 0, 0, $offset)
                . $name;

            $localData .= $localHeader;
            $centralDir .= $centralHeader;
            $offset += strlen($localHeader);
            $count++;
        }

        $eocd = "\x50\x4b\x05\x06"
            . pack('vvvvVVv', 0, 0, $count, $count, strlen($centralDir), $offset, 0);

        return $localData . $centralDir . $eocd;
    }
}
