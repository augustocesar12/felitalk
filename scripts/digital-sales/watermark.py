"""Generate a recipient-specific PDF. Inputs and outputs are private local files."""
import io
import json
import math
import sys
from pathlib import Path

try:
    from pypdf import PdfReader, PdfWriter, Transformation
    from reportlab.pdfbase import pdfmetrics
    from reportlab.pdfbase.ttfonts import TTFont
    from reportlab.pdfgen import canvas
    import reportlab

    FONT = "RecipientWatermark"
    pdfmetrics.registerFont(TTFont(FONT, str(Path(reportlab.__file__).parent / "fonts" / "Vera.ttf")))
except Exception:
    print("PDF_ERROR:DEPENDENCY", file=sys.stderr)
    sys.exit(1)


class UnsupportedPdf(ValueError):
    pass


def clean(value):
    return " ".join(str(value).split())[:255]


def fit(text, width, size):
    return min(size, width / max(pdfmetrics.stringWidth(text, FONT, 1), 1))


def overlay(width, height, name, date, reference):
    out = io.BytesIO()
    page = canvas.Canvas(out, pagesize=(width, height))
    label = f"{name} | {date} | {reference}"
    page.setFillColorRGB(0.25, 0.25, 0.25)
    page.setFillAlpha(0.13)
    page.saveState()
    page.translate(width / 2, height / 2)
    angle = math.degrees(math.atan2(height, width))
    page.rotate(angle)
    max_width = math.hypot(width, height) * 0.67
    page.setFont(FONT, fit(name, max_width, 28))
    page.drawCentredString(0, 0, name)
    page.setFont(FONT, fit(f"{date} | {reference}", max_width, 17))
    page.drawCentredString(0, -24, f"{date} | {reference}")
    page.restoreState()
    page.setFillAlpha(0.45)
    margin = max(5, min(12, width * 0.025))
    for x, rotation in ((margin, 90), (width - margin, -90)):
        page.saveState()
        page.translate(x, height / 2)
        page.rotate(rotation)
        page.setFont(FONT, fit(label, height * 0.9, 9))
        page.drawCentredString(0, 0, label)
        page.restoreState()
    page.showPage()
    page.save()
    out.seek(0)
    return out


def personalize(source, destination, identity):
    name, date, reference = (clean(identity[key]) for key in ("name", "date", "reference"))
    if not all((name, date, reference)):
        raise ValueError("Missing recipient identification")
    # Do not write identifying information to stdout/stderr or the command line.
    with open(source, "rb") as original:
        reader = PdfReader(original)
        if reader.is_encrypted or not 1 <= len(reader.pages) <= 1000:
            raise UnsupportedPdf("Unsupported PDF")
        writer = PdfWriter()
        for original_page in reader.pages:
            page = writer.add_page(original_page)
            if page.rotation:
                page.transfer_rotation_to_content()
            # Respect the visible crop area, including a shifted origin.
            box = page.cropbox
            width, height = float(box.width), float(box.height)
            if not all(math.isfinite(n) and 24 <= n <= 20000 for n in (width, height)):
                raise UnsupportedPdf("Unsupported page size")
            with overlay(width, height, name, date, reference) as stamp:
                page.merge_transformed_page(
                    PdfReader(stamp).pages[0],
                    Transformation().translate(float(box.left), float(box.bottom)),
                    over=True,
                )
        with open(destination, "wb") as result:
            writer.write(result)


if __name__ == "__main__":
    try:
        if sys.platform.startswith("linux"):
            import resource
            resource.setrlimit(resource.RLIMIT_AS, (768 * 1024**2, 768 * 1024**2))
            resource.setrlimit(resource.RLIMIT_FSIZE, (128 * 1024**2, 128 * 1024**2))
        personalize(sys.argv[1], sys.argv[2], json.load(sys.stdin))
    except UnsupportedPdf:
        print("PDF_ERROR:UNSUPPORTED", file=sys.stderr)
        sys.exit(1)
    except MemoryError:
        print("PDF_ERROR:MEMORY", file=sys.stderr)
        sys.exit(1)
    except OSError:
        print("PDF_ERROR:IO", file=sys.stderr)
        sys.exit(1)
    except Exception:
        # Keep buyer data, filesystem paths and PDF contents out of logs.
        print("PDF_ERROR:PROCESSING", file=sys.stderr)
        sys.exit(1)
