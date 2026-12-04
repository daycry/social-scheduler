import importlib.util
import json
from pathlib import Path
import struct
import subprocess
import sys
import tempfile
import unittest

from fontTools.ttLib import TTFont

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location("font_probe", ROOT / "scripts/studio/font_probe.py")
probe = importlib.util.module_from_spec(spec)
spec.loader.exec_module(probe)


class FontPreflightTests(unittest.TestCase):
    def test_woff_total_decoded_table_budget_cannot_hide_behind_header(self):
        data = bytearray(92)
        struct.pack_into(">4sIIHHI", data, 0, b"wOFF", 0x10000, len(data), 2, 0, 100)
        struct.pack_into(">4sIIII", data, 44, b"head", 84, 4, 17 * 1024 * 1024, 0)
        struct.pack_into(">4sIIII", data, 64, b"name", 88, 4, 17 * 1024 * 1024, 0)
        with self.assertRaises(ValueError):
            probe.preflight(bytes(data), 32 * 1024 * 1024)

    def test_real_licensed_ttf_and_woff2_pass_preflight(self):
        for ext in ("ttf", "woff2"):
            probe.preflight((ROOT / f"tests/Fixtures/fonts/SpaceGrotesk-Variable.{ext}").read_bytes(), 32 * 1024 * 1024)


class FontMetadataTests(unittest.TestCase):
    def setUp(self):
        self.source = self.temporary_font()
        self.normalized = self.temporary_font()

    def temporary_font(self):
        with tempfile.NamedTemporaryFile(suffix=".woff2", delete=False) as file:
            path = Path(file.name)
        self.addCleanup(path.unlink, missing_ok=True)
        return path

    def probe(self, source):
        result = subprocess.run(
            [sys.executable, "-I", spec.origin, str(source), str(self.normalized),
             str(8 * 1024 * 1024), str(32 * 1024 * 1024)],
            capture_output=True, text=True, encoding="utf-8", timeout=20,
        )
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        metadata = json.loads(result.stdout)
        self.assertTrue(metadata["ok"])
        return metadata["family"], metadata["weight"], metadata["style"]

    def test_static_woff2_prefers_typographic_family_to_legacy_default_instance(self):
        for weight in (300, 700):
            with self.subTest(weight=weight):
                source = ROOT / f"tests/Fixtures/fonts/SpaceGrotesk-{weight}.woff2"
                self.assertEqual(self.probe(source), ("Space Grotesk", weight, "normal"))

    def test_fontsource_static_instances_drop_the_stale_variable_default_name(self):
        # @fontsource instances of a variable font keep «Space Grotesk Light» (the default instance) in nameID 16/1.
        for weight in (300, 500, 700):
            with self.subTest(weight=weight):
                source = ROOT / f"tests/Fixtures/fonts/fontsource-space-grotesk-{weight}.woff2"
                self.assertEqual(self.probe(source), ("Space Grotesk", weight, "normal"))

    def test_genuine_static_family_keeps_a_weight_word_in_its_name(self):
        source = ROOT / "tests/Fixtures/fonts/fontsource-archivo-black-400.woff2"
        self.assertEqual(self.probe(source), ("Archivo Black", 400, "normal"))

    def test_legacy_family_drops_only_confirmed_style_suffixes(self):
        for name, weight, italic, expected in (
            ("Space Grotesk Light", 300, False, "Space Grotesk"),
            ("Space Grotesk Bold", 700, False, "Space Grotesk"),
            ("Atlas ExtraLight", 200, False, "Atlas"),
            ("Atlas Extra Light", 200, False, "Atlas"),
            ("Atlas Extra Light", 300, False, "Atlas Extra Light"),
            ("Atlas Thin", 100, False, "Atlas"),
            ("Atlas Regular", 400, False, "Atlas"),
            ("Atlas Medium", 500, False, "Atlas"),
            ("Atlas Semi Bold", 600, False, "Atlas"),
            ("Atlas ExtraBold", 800, False, "Atlas"),
            ("Atlas Black", 900, False, "Atlas"),
            ("AtlasBoldItalic", 700, True, "Atlas"),
            ("Atlas Italic", 400, True, "Atlas"),
            ("Atlas Italic", 400, False, "Atlas Italic"),
            ("Atlas Black", 400, False, "Atlas Black"),
            ("Daylight", 300, False, "Daylight"),
        ):
            with self.subTest(name=name, weight=weight, italic=italic):
                with TTFont(ROOT / "tests/Fixtures/fonts/SpaceGrotesk-700.woff2") as font:
                    # A genuine static family: without the STAT wght axis left by instancing a variable font.
                    del font["STAT"]
                    font["name"].removeNames(nameID=16)
                    font["name"].removeNames(nameID=1)
                    font["name"].setName(name, 1, 3, 1, 0x409)
                    font["OS/2"].usWeightClass = weight
                    font["OS/2"].fsSelection = (font["OS/2"].fsSelection & ~0x41) | int(italic)
                    font["head"].macStyle = (font["head"].macStyle & ~2) | (int(italic) << 1)
                    font.save(self.source)
                self.assertEqual(self.probe(self.source), (expected, weight, "italic" if italic else "normal"))

    def test_weight_comes_from_os2_even_when_variable_default_differs(self):
        with TTFont(ROOT / "tests/Fixtures/fonts/SpaceGrotesk-Variable.woff2") as font:
            font["OS/2"].usWeightClass = 500
            font.save(self.source)
        self.assertEqual(self.probe(self.source), ("Space Grotesk", 500, "normal"))


if __name__ == "__main__":
    unittest.main()
