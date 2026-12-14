import importlib.util
import os
from pathlib import Path
import tempfile
import unittest


@unittest.skipUnless(os.name == 'posix', 'Requires the production POSIX no-follow filesystem API')
class PrivateImportCleanupTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name).resolve()
        self.root.chmod(0o700)
        (self.root / '.batch-locks').mkdir(mode=0o700)
        self.token = 'a' * 48
        self.batch = self.root / self.token
        self.batch.mkdir(mode=0o700)
        self.media = self.batch / ('0001-' + 'b' * 32 + '.png')
        self.media.write_bytes(b'disposable fixture')
        self.control = self.root / ('c' * 48)
        self.control.mkdir(mode=0o700)
        (self.control / 'keep.txt').write_text('control')
        spec = importlib.util.spec_from_file_location('cleanup', Path(__file__).resolve().parents[1] / 'public/app/account_lifecycle_cleanup.py')
        self.worker = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.worker)

    def test_exact_batch_and_retry(self):
        self.worker.erase(str(self.root), self.token)
        self.worker.erase(str(self.root), self.token)
        self.assertFalse(self.batch.exists())
        self.assertEqual((self.control / 'keep.txt').read_text(), 'control')

    def test_symlink_cannot_reach_another_studio(self):
        self.media.unlink()
        self.media.symlink_to(self.control / 'keep.txt')
        with self.assertRaises(ValueError):
            self.worker.erase(str(self.root), self.token)
        self.assertEqual((self.control / 'keep.txt').read_text(), 'control')

    def test_quarantined_partial_batch(self):
        quarantine = self.root / ('.deleting-' + self.token + '-' + 'd' * 16)
        self.batch.rename(quarantine)
        self.worker.erase(str(self.root), self.token)
        self.assertFalse(quarantine.exists())
        self.assertTrue(self.control.exists())


if __name__ == '__main__':
    unittest.main()
