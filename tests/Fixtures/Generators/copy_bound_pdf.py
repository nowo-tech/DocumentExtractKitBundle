#!/usr/bin/env python3
"""Fixtures of the bounded PDF copy sent to remote engines (audit ZLA-v3). Deterministic output (no dates, no ids);
run from the bundle root:
python3 tests/Fixtures/Generators/copy_bound_pdf.py --shared-image | --hidden-pages | --hidden-dest | --hidden-tree

--shared-image writes tests/Fixtures/Files/shared-image-20-pages.pdf: 20 honest pages drawing one shared,
incompressible 75 KiB image. pdfseparate copies the image into every page file, so cutting all 20 pages yields about
1.5 MiB from a 76 KiB source (ZLA-v3-L-1); refused only under a small `engines.pdf_pages.max_bytes`.

--hidden-pages writes tests/Fixtures/Files/hidden-pages-pieceinfo.pdf: a page tree of /Count 1 over one page whose
/PieceInfo private data references three more /Type /Page objects; --hidden-dest writes
tests/Fixtures/Files/hidden-pages-dest.pdf, where a link annotation's /Dest references them instead. The catalog, the
tree and every page live in a FlateDecode object stream, so no `/Type /Page` is visible in the raw bytes: pdfinfo
counts 1 page and so does the intake (ZLA-v3-I-1).

--hidden-tree writes tests/Fixtures/Files/hidden-page-tree.pdf: one counted page whose /PieceInfo private data
references a second, empty page tree (`/Type /Pages`, no kids): one page object, two page trees (ZLA-v4-I-4).
"""
import struct
import sys
import zlib

MODE = next((a for a in sys.argv[1:] if a.startswith('--')), '--shared-image')
OUT = {
    '--shared-image': 'tests/Fixtures/Files/shared-image-20-pages.pdf',
    '--hidden-pages': 'tests/Fixtures/Files/hidden-pages-pieceinfo.pdf',
    '--hidden-dest': 'tests/Fixtures/Files/hidden-pages-dest.pdf',
    '--hidden-tree': 'tests/Fixtures/Files/hidden-page-tree.pdf',
}[MODE]

in_stream = {}   # objects stored in the object stream
plain = {}       # stream objects (not allowed in an object stream)

if MODE == '--shared-image':
    PAGES, SIDE = 20, 160
    image, content = 3, 4
    kids = list(range(5, 5 + PAGES))
    in_stream[1] = b'<< /Type /Catalog /Pages 2 0 R >>'
    in_stream[2] = ('<< /Type /Pages /Kids [%s] /Count %d /MediaBox [0 0 595 842] >>'
                    % (' '.join('%d 0 R' % n for n in kids), PAGES)).encode()
    state, data = 0x2545F491, bytearray()
    while len(data) < SIDE * SIDE * 3:  # xorshift32: incompressible, reproducible
        state ^= (state << 13) & 0xFFFFFFFF
        state ^= state >> 17
        state ^= (state << 5) & 0xFFFFFFFF
        data += struct.pack('>I', state)
    data = bytes(data[:SIDE * SIDE * 3])
    plain[image] = (b'<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB '
                    b'/BitsPerComponent 8 /Length %d >>' % (SIDE, SIDE, len(data)), data)
    draw = b'q 160 0 0 160 100 600 cm /Im0 Do Q'
    plain[content] = (b'<< /Length %d >>' % len(draw), draw)
    for n in kids:
        in_stream[n] = b'<< /Type /Page /Parent 2 0 R /Resources << /XObject << /Im0 3 0 R >> >> /Contents 4 0 R >>'
elif MODE == '--hidden-tree':
    in_stream[1] = b'<< /Type /Catalog /Pages 2 0 R >>'
    in_stream[2] = b'<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 595 842] >>'
    in_stream[3] = (b'<< /Type /Page /Parent 2 0 R /PieceInfo << /Nowo << /LastModified (D:20260101000000Z) '
                    b'/Private 4 0 R >> >> >>')
    in_stream[4] = b'<< /Type /Pages /Kids [] /Count 0 >>'
else:
    hidden = [4, 5, 6]
    in_stream[1] = b'<< /Type /Catalog /Pages 2 0 R >>'
    in_stream[2] = b'<< /Type /Pages /Kids [3 0 R] /Count 1 /MediaBox [0 0 595 842] >>'
    refs = ' '.join('%d 0 R' % n for n in hidden)
    if MODE == '--hidden-pages':
        in_stream[3] = ('<< /Type /Page /Parent 2 0 R /PieceInfo << /Nowo << /LastModified (D:20260101000000Z) '
                        '/Private [%s] >> >> >>' % refs).encode()
    else:
        in_stream[3] = b'<< /Type /Page /Parent 2 0 R /Annots [7 0 R] >>'
        in_stream[7] = b'<< /Type /Annot /Subtype /Link /Rect [0 0 10 10] /Border [0 0 0] /Dest [4 0 R /Fit] >>'
    for n in hidden:
        nxt = '/Annots [%d 0 R]' % (100 + n) if MODE == '--hidden-dest' and n != hidden[-1] else ''
        in_stream[n] = ('<< /Type /Page /Parent 2 0 R %s>>' % nxt).encode()
        if MODE == '--hidden-dest' and n != hidden[-1]:
            in_stream[100 + n] = ('<< /Type /Annot /Subtype /Link /Rect [0 0 10 10] /Border [0 0 0] /Dest [%d 0 R /Fit] >>'
                                  % (n + 1)).encode()

order = sorted(in_stream)
header_parts, body, offset = [], b'', 0
for n in order:
    header_parts.append('%d %d' % (n, offset))
    chunk = in_stream[n] + b'\n'
    body += chunk
    offset += len(chunk)
header = (' '.join(header_parts) + '\n').encode()
objstm_number = max(order + list(plain)) + 1
xref_number = objstm_number + 1
packed = zlib.compress(header + body, 9)

out = b'%PDF-1.5\n%\xe2\xe3\xcf\xd3\n'
offsets = {}
for n in sorted(plain):
    offsets[n] = len(out)
    dictionary, data = plain[n]
    out += b'%d 0 obj\n' % n + dictionary + b'\nstream\n' + data + b'\nendstream\nendobj\n'
offsets[objstm_number] = len(out)
out += (b'%d 0 obj\n<< /Type /ObjStm /N %d /First %d /Filter /FlateDecode /Length %d >>\nstream\n'
        % (objstm_number, len(order), len(header), len(packed))) + packed + b'\nendstream\nendobj\n'
xref_offset = len(out)

rows = [struct.pack('>BIH', 0, 0, 0xFFFF)]
for n in range(1, xref_number + 1):
    if n in in_stream:
        rows.append(struct.pack('>BIH', 2, objstm_number, order.index(n)))
    elif n in offsets:
        rows.append(struct.pack('>BIH', 1, offsets[n], 0))
    elif n == xref_number:
        rows.append(struct.pack('>BIH', 1, xref_offset, 0))
    else:
        rows.append(struct.pack('>BIH', 0, 0, 0))
xref = zlib.compress(b''.join(rows), 9)
out += (b'%d 0 obj\n<< /Type /XRef /Size %d /W [1 4 2] /Root 1 0 R /Filter /FlateDecode /Length %d >>\nstream\n'
        % (xref_number, xref_number + 1, len(xref))) + xref + b'\nendstream\nendobj\n'
out += b'startxref\n%d\n%%%%EOF\n' % xref_offset

with open(OUT, 'wb') as handle:
    handle.write(out)
