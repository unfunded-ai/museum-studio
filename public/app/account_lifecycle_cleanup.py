"""Bounded POSIX no-follow erasure for one account-owned private import token.

Invoked by the lifecycle service only after the studio is disabled and its
ownership row retained. No network, recursive globbing, or shell expansion.
"""
import fcntl
import os
import re
import stat
import sys


def erase(root, token):
    if os.name != 'posix' or not re.fullmatch(r'[a-f0-9]{48,64}', token):
        raise ValueError('Secure cleanup platform or token unavailable')
    if not os.path.isabs(root) or os.path.realpath(root) != os.path.normpath(root):
        raise ValueError('Private root must be a canonical absolute path')
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    root_fd = os.open(root, flags)
    try:
        identity = os.fstat(root_fd)
        if identity.st_uid != os.geteuid() or identity.st_mode & 0o077:
            raise ValueError('Private root must be owned by this service and owner-only')
        locks_fd = os.open('.batch-locks', flags, dir_fd=root_fd)
        try:
            lock_fd = os.open(token + '.lock', os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600, dir_fd=locks_fd)
            try:
                if not stat.S_ISREG(os.fstat(lock_fd).st_mode):
                    raise ValueError('Invalid batch lock')
                fcntl.flock(lock_fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
                names = [n for n in os.listdir(root_fd) if n == token or re.fullmatch(r'\.deleting-' + token + r'-[a-f0-9]{16}', n)]
                for name in names:
                    batch_fd = os.open(name, flags, dir_fd=root_fd)
                    try:
                        entries = os.listdir(batch_fd)
                        for entry in entries:
                            if not re.fullmatch(r'(?:\d{4}-[a-f0-9]{32}\.(?:jpg|png|webp)|\.incoming-[a-f0-9]{32})', entry):
                                raise ValueError('Unexpected private batch entry')
                            info = os.stat(entry, dir_fd=batch_fd, follow_symlinks=False)
                            if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
                                raise ValueError('Linked or non-regular private batch entry')
                        for entry in entries:
                            os.unlink(entry, dir_fd=batch_fd)
                    finally:
                        os.close(batch_fd)
                    os.rmdir(name, dir_fd=root_fd)
                os.fsync(root_fd)
            finally:
                os.close(lock_fd)
        finally:
            os.close(locks_fd)
    finally:
        os.close(root_fd)


if __name__ == '__main__':
    try:
        if len(sys.argv) != 3:
            raise ValueError('Exactly one private root and batch token are required')
        erase(sys.argv[1], sys.argv[2])
    except Exception:
        print('Private import erasure incomplete.', file=sys.stderr)
        sys.exit(1)
