#!/usr/bin/env python3
"""Generate tray icons with unread badges for Roundcube Desktop."""

import struct
from io import BytesIO
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

OUT = Path(__file__).resolve().parent.parent / "public" / "tray"
FONT = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"

COLORS = {
    "envelope": (37, 99, 235, 255),
    "paper": (255, 255, 255, 255),
    "badge": (239, 68, 68, 255),
    "text": (255, 255, 255, 255),
}


def font(size: int) -> ImageFont.FreeTypeFont:
    try:
        return ImageFont.truetype(FONT, size)
    except OSError:
        return ImageFont.load_default()


def draw_icon(size: int, count: int) -> Image.Image:
    scale = size / 22
    image = Image.new("RGBA", (size, size), (0, 0, 0, 0))
    draw = ImageDraw.Draw(image)

    # Envelope body
    left, top, right, bottom = 2 * scale, 5 * scale, 20 * scale, 18 * scale
    radius = 2.5 * scale
    draw.rounded_rectangle([left, top, right, bottom], radius=radius, fill=COLORS["envelope"])

    # Envelope flap
    draw.line(
        [(left + 1.5 * scale, top + 2 * scale), (size / 2, top + 8 * scale), (right - 1.5 * scale, top + 2 * scale)],
        fill=COLORS["paper"],
        width=max(1, round(1.4 * scale)),
    )

    if count > 0:
        label = "99+" if count > 99 else str(count)
        badge_size = 12 * scale if count <= 99 else 15 * scale
        bx, by = size - badge_size - 1, 0
        draw.ellipse([bx, by, bx + badge_size, by + badge_size], fill=COLORS["badge"])

        badge_font = font(max(7, round((9 if count <= 99 else 7) * scale)))
        text_box = draw.textbbox((0, 0), label, font=badge_font)
        text_w = text_box[2] - text_box[0]
        text_h = text_box[3] - text_box[1]
        draw.text(
            (bx + (badge_size - text_w) / 2, by + (badge_size - text_h) / 2 - 1 * scale),
            label,
            font=badge_font,
            fill=COLORS["text"],
        )

    return image


def write_icns(image: Image.Image, path: Path) -> None:
    """Write a modern PNG-based ICNS container without macOS tooling."""
    entries = [
        ("icp4", 16),
        ("icp5", 32),
        ("icp6", 64),
        ("ic07", 128),
        ("ic08", 256),
        ("ic09", 512),
        ("ic10", 1024),
        ("ic11", 32),
        ("ic12", 64),
        ("ic13", 128),
        ("ic14", 256),
    ]

    body = b""

    for kind, size in entries:
        buffer = BytesIO()
        image.resize((size, size), Image.LANCZOS).save(buffer, format="PNG")
        data = buffer.getvalue()
        body += kind.encode("ascii") + struct.pack(">I", len(data) + 8) + data

    path.write_bytes(b"icns" + struct.pack(">I", len(body) + 8) + body)


def main() -> None:
    OUT.mkdir(parents=True, exist_ok=True)

    for count in list(range(0, 100)) + [100]:
        name = "100" if count == 100 else str(count)
        draw_icon(22, count).save(OUT / f"tray-{name}.png")
        draw_icon(44, count).save(OUT / f"tray-{name}@2x.png")

    app_icon = draw_icon(1024, 0)
    public = OUT.parent

    app_icon.save(public / "icon.png")
    app_icon.save(public / "icon.ico", sizes=[(16, 16), (32, 32), (48, 48), (64, 64), (128, 128), (256, 256)])
    write_icns(app_icon, public / "icon.icns")

    print(f"Generated tray and application icons in {OUT.parent}")


if __name__ == "__main__":
    main()
