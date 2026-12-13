#!/usr/bin/env python3
"""Generate application and tray icons from the app icon."""

import struct
from io import BytesIO
from pathlib import Path

from PIL import Image, ImageChops, ImageDraw, ImageFont

PUBLIC = Path(__file__).resolve().parent.parent / "public"
OUT = PUBLIC / "tray"
LOGO = PUBLIC / "images" / "app-icon.png"
FONT = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"

BADGE = (239, 68, 68, 255)
TEXT = (255, 255, 255, 255)


def font(size: int) -> ImageFont.FreeTypeFont:
    try:
        return ImageFont.truetype(FONT, size)
    except OSError:
        return ImageFont.load_default()


def logo_image() -> Image.Image:
    if not LOGO.is_file():
        raise SystemExit(f"App icon not found at {LOGO}")

    return Image.open(LOGO).convert("RGBA")


def draw_icon(base: Image.Image, size: int, count: int) -> Image.Image:
    scale = size / 22
    image = base.resize((size, size), Image.LANCZOS)
    draw = ImageDraw.Draw(image)

    if count > 0:
        label = "99+" if count > 99 else str(count)
        badge_size = 12 * scale if count <= 99 else 15 * scale
        bx, by = size - badge_size - 1, 0

        draw.ellipse([bx, by, bx + badge_size, by + badge_size], fill=BADGE)

        badge_font = font(max(7, round((9 if count <= 99 else 7) * scale)))
        text_box = draw.textbbox((0, 0), label, font=badge_font)
        text_w = text_box[2] - text_box[0]
        text_h = text_box[3] - text_box[1]

        draw.text(
            (bx + (badge_size - text_w) / 2, by + (badge_size - text_h) / 2 - 1 * scale),
            label,
            font=badge_font,
            fill=TEXT,
        )

    return image


def draw_template_icon(base: Image.Image, size: int) -> Image.Image:
    """Convert the app icon to a macOS menu bar template image.

    Electron tints images whose name ends in ``Template`` with the menu bar
    foreground colour, so only the alpha channel matters. The luminance of the
    app icon becomes that alpha: the light envelope stays solid while the
    coloured background becomes partially transparent. The source alpha keeps
    the rounded icon silhouette.
    """
    image = base.resize((size, size), Image.LANCZOS).convert("RGBA")
    luminance = image.convert("L")

    # Keep the background visible at 40% and make the light envelope solid.
    floor, span, low, width = 102, 153, 148, 56
    lut = [
        max(0, min(255, round(floor + span * min(1.0, max(0.0, (value - low) / width)))))
        for value in range(256)
    ]

    mask = ImageChops.multiply(luminance.point(lut), image.getchannel("A"))

    template = Image.new("RGBA", (size, size), (0, 0, 0, 0))
    template.putalpha(mask)

    return template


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
    base = logo_image()
    OUT.mkdir(parents=True, exist_ok=True)

    for count in list(range(0, 100)) + [100]:
        name = "100" if count == 100 else str(count)
        draw_icon(base, 22, count).save(OUT / f"tray-{name}.png")
        draw_icon(base, 44, count).save(OUT / f"tray-{name}@2x.png")

    draw_template_icon(base, 22).save(OUT / "trayTemplate.png")
    draw_template_icon(base, 44).save(OUT / "trayTemplate@2x.png")

    app_icon = base.resize((512, 512), Image.LANCZOS)
    app_icon.save(PUBLIC / "icon.png")
    app_icon.save(
        PUBLIC / "icon.ico",
        sizes=[(16, 16), (32, 32), (48, 48), (64, 64), (128, 128), (256, 256)],
    )
    app_icon.save(
        PUBLIC / "favicon.ico",
        sizes=[(16, 16), (32, 32), (48, 48), (64, 64)],
    )
    write_icns(app_icon, PUBLIC / "icon.icns")

    print(f"Generated Roundcube application and tray icons in {PUBLIC}")


if __name__ == "__main__":
    main()
