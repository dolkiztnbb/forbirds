"""Reproducible, opaque GIF strips for CSS1 browsers (no Pillow/GD dependency)."""
from pathlib import Path
import struct

ROOT = Path(__file__).resolve().parents[1] / 'public/static/old'
GRADIENTS = {
    'title': ('0066ff', '375786', 25),
    'sub': ('e9eaeb', '868787', 30),
    'sidebar': ('b6b7b8', '868787', 1024),
    'post': ('f1f1f1', 'cfd4d4', 256),
    'file': ('f1f1f1', 'b7b9b9', 110),
}


def gradient(start, end, height):
    a, b = [bytes.fromhex(value) for value in (start, end)]
    palette = bytes(round(a[c] + (b[c] - a[c]) * i / 255) for i in range(256) for c in range(3))
    # Clear between pixels: intentionally simple 9-bit LZW with no dictionary growth.
    codes = [code for y in range(height) for code in (256, round(y * 255 / (height - 1)))] + [257]
    bits = sum(code << (index * 9) for index, code in enumerate(codes))
    data = bits.to_bytes((len(codes) * 9 + 7) // 8, 'little')
    blocks = b''.join(bytes([len(data[i:i + 255])]) + data[i:i + 255] for i in range(0, len(data), 255))
    size = struct.pack('<HH', 1, height)
    return b'GIF89a' + size + b'\xf7\x00\x00' + palette + b',' + b'\x00' * 4 + size + b'\x00\x08' + blocks + b'\x00;'


if __name__ == '__main__':
    ROOT.mkdir(parents=True, exist_ok=True)
    for name, (start, end, height) in GRADIENTS.items():
        (ROOT / (name + '.gif')).write_bytes(gradient(start, end, height))
