#!/usr/bin/env python3
"""HEIC fixtures of the image converter tests (0.2.0 slice S7).

heic-small.heic is a 64x48 test pattern encoded with libheif's own encoder:

    heif-enc -q 50 -o heic-small.heic in.png      (libheif 1.19, x265)

This script derives the two hostile files from it:

- heic-oversized.heic: the same file whose `ispe` box claims 9000 x 9000 pixels (81 megapixels, above the default
  cap of 40 but below libheif's own limit), so the converter must refuse it before decoding;
- heic-truncated.heic: the first half of the file (no complete `meta` box).

Run from tests/Fixtures/Files: python3 ../Generators/heic_fixtures.py
"""
import struct

small = bytearray(open('heic-small.heic', 'rb').read())
at = small.find(b'ispe')
oversized = bytearray(small)
struct.pack_into('>II', oversized, at + 8, 9000, 9000)
open('heic-oversized.heic', 'wb').write(oversized)
open('heic-truncated.heic', 'wb').write(small[: len(small) // 2])
