import importlib.util
import os
from pathlib import Path
import stat
import tempfile
import unittest

spec = importlib.util.spec_from_file_location(
    "runtime_permissions", Path(__file__).resolve().parents[2] / "deployment/runtime-permissions.py"
)
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class RuntimePermissionsTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.base = Path(self.temp.name)
        self.release = self.base / "release"
        self.storage = self.base / "storage"
        for path in (self.release / "bootstrap/cache", self.storage / "app/private", self.storage / "app/public", self.storage / "framework", self.storage / "logs"):
            path.mkdir(parents=True)

    def repair(self):
        module.repair(str(self.release), str(self.storage), os.getuid(), os.getgid())

    def test_repairs_runtime_files_and_traversable_release_without_publicizing_private_media(self):
        os.chmod(self.release, 0o700)
        audio = self.storage / "app/private/org-5/audio.ogg"
        audio.parent.mkdir(mode=0o700)
        audio.write_bytes(b"OggS")
        log = self.storage / "logs/transcriptions.log"
        log.write_text("runtime log")
        self.repair()
        self.assertEqual(stat.S_IMODE(self.release.stat().st_mode), 0o755)
        self.assertEqual(stat.S_IMODE(audio.stat().st_mode), 0o640)
        self.assertEqual(stat.S_IMODE(log.stat().st_mode), 0o640)
        self.assertEqual(stat.S_IMODE(audio.parent.stat().st_mode), 0o750)
        self.assertEqual(audio.read_bytes(), b"OggS")

    def test_refuses_storage_symlink_and_does_not_change_its_target(self):
        victim = self.base / "other-product.txt"
        victim.write_text("unrelated application")
        os.chmod(victim, 0o400)
        (self.storage / "app/private/link").symlink_to(victim)
        with self.assertRaises(ValueError):
            self.repair()
        self.assertEqual(stat.S_IMODE(victim.stat().st_mode), 0o400)

    def test_refuses_hard_link_to_a_file_outside_storage(self):
        victim = self.base / "other-product.txt"
        victim.write_text("unrelated application")
        os.chmod(victim, 0o400)
        os.link(victim, self.storage / "app/private/hardlink")
        with self.assertRaises(ValueError):
            self.repair()
        self.assertEqual(stat.S_IMODE(victim.stat().st_mode), 0o400)

    def test_refuses_a_symlink_in_a_parent_directory(self):
        (self.release / "bootstrap/cache").rmdir()
        (self.release / "bootstrap/cache").symlink_to(self.storage / "app/public", target_is_directory=True)
        with self.assertRaises(OSError):
            self.repair()


if __name__ == "__main__":
    unittest.main()
