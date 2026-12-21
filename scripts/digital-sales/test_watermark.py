import tempfile
import unittest
from pathlib import Path
from pypdf import PdfReader, PdfWriter
from reportlab.pdfgen import canvas
from watermark import personalize


class WatermarkTest(unittest.TestCase):
    def test_mixed_pages_rotated_crop_and_original_preserved(self):
        with tempfile.TemporaryDirectory() as tmp:
            tmp = Path(tmp)
            base = tmp / "base.pdf"
            original = tmp / "original.pdf"
            result = tmp / "result.pdf"
            c = canvas.Canvas(str(base), pagesize=(595, 842))
            c.drawString(50, 500, "Original 1")
            c.showPage()
            c.setPageSize((720, 400))
            c.drawString(90, 200, "Original 2")
            c.showPage()
            c.save()
            reader = PdfReader(base)
            reader.pages[1].rotate(90)
            reader.pages[1].cropbox.lower_left = (20, 20)
            reader.pages[1].cropbox.upper_right = (700, 380)
            writer = PdfWriter()
            for p in reader.pages:
                writer.add_page(p)
            writer.write(original)
            initial = original.read_bytes()
            personalize(original, result, {"name": "João da Silva", "date": "21/12/2026", "reference": "Pedido 123"})
            pages = PdfReader(result).pages
            self.assertEqual(len(pages), 2)
            for i, p in enumerate(pages, 1):
                txt = p.extract_text()
                self.assertIn("João da Silva", txt)
                self.assertIn("21/12/2026", txt)
                self.assertIn("Pedido 123", txt)
                self.assertIn(f"Original {i}", txt)
                self.assertGreaterEqual(txt.count("João da Silva"), 3)
            self.assertEqual(original.read_bytes(), initial)

    def test_encrypted_document_fails_closed(self):
        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "encrypted.pdf"
            output = Path(tmp) / "result.pdf"
            writer = PdfWriter()
            writer.add_blank_page(100, 100)
            writer.encrypt("secret")
            writer.write(source)
            with self.assertRaises(ValueError):
                personalize(source, output, {"name": "Cliente", "date": "21/12/2026", "reference": "Cortesia 1"})
            self.assertFalse(output.exists())


if __name__ == "__main__":
    unittest.main()
