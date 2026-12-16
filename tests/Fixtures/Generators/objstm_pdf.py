#!/usr/bin/env python3
"""Writes tests/Fixtures/Files/objstm-50-pages.pdf: a PDF 1.5 whose catalog, page tree and 50 pages all live in one
FlateDecode object stream (/ObjStm) behind a compressed cross-reference stream, so no `/Type /Page` is visible in the
raw bytes. Deterministic output (no dates, no ids); run from the bundle root: python3 tests/Fixtures/Generators/objstm_pdf.py

With --spoof-title it writes tests/Fixtures/Files/objstm-50-pages-spoofed-title.pdf instead: the same 50 pages plus an
Info dictionary whose Title holds a newline and a forged `Pages: 1` line, which pdfinfo prints before the real
`Pages: 50` line (audit ZLA-v-M-1).

With --count-lie it writes tests/Fixtures/Files/objstm-50-pages-count-1.pdf: the same 50 pages in /Kids but a page
tree claiming /Count 1, so pdfinfo reports 1 page while a reader that walks /Kids sees 50 (audit ZLA-v2-L-1).
"""
import struct
import sys
import zlib

PAGES = 50
SPOOF = '--spoof-title' in sys.argv[1:]
COUNT_LIE = '--count-lie' in sys.argv[1:]
paths = [a for a in sys.argv[1:] if not a.startswith('--')]
OUT = paths[0] if paths else (
    'tests/Fixtures/Files/objstm-50-pages-spoofed-title.pdf' if SPOOF
    else 'tests/Fixtures/Files/objstm-50-pages-count-1.pdf' if COUNT_LIE
    else 'tests/Fixtures/Files/objstm-50-pages.pdf')

first_page = 3
objects = {
    1: b'<< /Type /Catalog /Pages 2 0 R >>',
    2: ('<< /Type /Pages /Kids [%s] /Count %d /MediaBox [0 0 595 842] >>'
        % (' '.join('%d 0 R' % n for n in range(first_page, first_page + PAGES)), 1 if COUNT_LIE else PAGES)).encode(),
}
for n in range(first_page, first_page + PAGES):
    objects[n] = b'<< /Type /Page /Parent 2 0 R >>'
info = None
if SPOOF:
    info = first_page + PAGES
    objects[info] = b'<< /Title (x\\nPages:           1) >>'

in_stream = sorted(objects)
header_parts, body, offset = [], b'', 0
for n in in_stream:
    header_parts.append('%d %d' % (n, offset))
    chunk = objects[n] + b'\n'
    body += chunk
    offset += len(chunk)
header = (' '.join(header_parts) + '\n').encode()
objstm_number = max(in_stream) + 1
xref_number = objstm_number + 1
packed = zlib.compress(header + body, 9)

out = b'%PDF-1.5\n%\xe2\xe3\xcf\xd3\n'
objstm_offset = len(out)
out += (b'%d 0 obj\n<< /Type /ObjStm /N %d /First %d /Filter /FlateDecode /Length %d >>\nstream\n'
        % (objstm_number, len(in_stream), len(header), len(packed))) + packed + b'\nendstream\nendobj\n'
xref_offset = len(out)

rows = [struct.pack('>BIH', 0, 0, 0xFFFF)]
for n in range(1, xref_number + 1):
    if n in objects:
        rows.append(struct.pack('>BIH', 2, objstm_number, in_stream.index(n)))
    elif n == objstm_number:
        rows.append(struct.pack('>BIH', 1, objstm_offset, 0))
    else:
        rows.append(struct.pack('>BIH', 1, xref_offset, 0))
xref = zlib.compress(b''.join(rows), 9)
info_ref = (b' /Info %d 0 R' % info) if info else b''
out += (b'%d 0 obj\n<< /Type /XRef /Size %d /W [1 4 2] /Root 1 0 R%s /Filter /FlateDecode /Length %d >>\nstream\n'
        % (xref_number, xref_number + 1, info_ref, len(xref))) + xref + b'\nendstream\nendobj\n'
out += b'startxref\n%d\n%%%%EOF\n' % xref_offset

with open(OUT, 'wb') as handle:
    handle.write(out)
