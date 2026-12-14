"""Private import media I/O through directory descriptors; never follows links.

The caller journals a random destination before invoking this helper. A retry
may verify an existing identical file, but cannot replace it. No deletion API.
"""
import hashlib
import json
import os
import re
import stat
import sys

MAX_BYTES = 10 * 1024 * 1024


def open_root(root):
    if os.name != 'posix' or not os.path.isabs(root):
        raise ValueError('Secure media storage is unavailable')
    parts = root.split('/')[1:]
    if not parts or any(p in ('', '.', '..') for p in parts):
        raise ValueError('Canonical absolute root required')
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    fd = os.open('/', flags)
    try:
        for part in parts:
            child = os.open(part, flags, dir_fd=fd)
            os.close(fd)
            fd = child
            info = os.fstat(fd)
            if info.st_mode & 0o022 and not info.st_mode & stat.S_ISVTX:
                raise ValueError('Writable ancestor rejected')
        if os.fstat(fd).st_uid != os.geteuid():
            raise ValueError('Media root owner mismatch')
        return fd
    except Exception:
        os.close(fd)
        raise


def store(root, relative, digest, source=None):
    if not re.fullmatch(r'[1-9][0-9]*/artworks/[1-9][0-9]*/[a-f0-9]{40}\.(jpg|png|webp)', relative):
        raise ValueError('Invalid private media destination')
    if not re.fullmatch(r'[a-f0-9]{64}', digest):
        raise ValueError('Invalid media digest')
    root_fd = open_root(root)
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    directory_fd = os.dup(root_fd)
    file_fd = None
    try:
        for part in relative.split('/')[:-1]:
            if source is not None:
                try:
                    os.mkdir(part, 0o700, dir_fd=directory_fd)
                    os.fsync(directory_fd)
                except FileExistsError:
                    pass
            child = os.open(part, flags, dir_fd=directory_fd)
            info = os.fstat(child)
            if info.st_uid != os.geteuid() or info.st_mode & 0o022:
                os.close(child)
                raise ValueError('Unsafe media directory')
            os.close(directory_fd)
            directory_fd = child
        name = relative.split('/')[-1]
        if source is not None:
            data = source.read(MAX_BYTES + 1)
            if not data or len(data) > MAX_BYTES or hashlib.sha256(data).hexdigest() != digest:
                raise ValueError('Media content mismatch')
            try:
                file_fd = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=directory_fd)
            except FileExistsError:
                pass  # Verify below; never overwrite or trust an existing entry.
            if file_fd is not None:
                remaining = memoryview(data)
                while remaining:
                    written = os.write(file_fd, remaining)
                    if written <= 0:
                        raise ValueError('Incomplete media write')
                    remaining = remaining[written:]
                os.fsync(file_fd)
                os.close(file_fd)
                file_fd = None
                os.fsync(directory_fd)
        file_fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW, dir_fd=directory_fd)
        info = os.fstat(file_fd)
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_uid != os.geteuid() or info.st_mode & 0o077:
            raise ValueError('Unsafe private media file')
        if not 0 < info.st_size <= MAX_BYTES:
            raise ValueError('Invalid media size')
        checksum = hashlib.sha256()
        total = 0
        while True:
            block = os.read(file_fd, min(65536, MAX_BYTES + 1 - total))
            if not block:
                break
            total += len(block)
            if total > MAX_BYTES:
                raise ValueError('Media changed during verification')
            checksum.update(block)
        after = os.fstat(file_fd)
        if total != info.st_size or (after.st_size, after.st_mtime_ns, after.st_ctime_ns) != (info.st_size, info.st_mtime_ns, info.st_ctime_ns) or checksum.hexdigest() != digest:
            raise ValueError('Media changed during verification')
        # Reopen through the canonical path to catch detached/replaced ancestors.
        check_fd = open_root(root)
        try:
            for part in relative.split('/')[:-1]:
                child = os.open(part, flags, dir_fd=check_fd)
                os.close(check_fd)
                check_fd = child
            current = os.stat(name, dir_fd=check_fd, follow_symlinks=False)
            if (current.st_dev, current.st_ino) != (info.st_dev, info.st_ino):
                raise ValueError('Media destination changed')
        finally:
            os.close(check_fd)
        return {'size': total, 'sha256': digest}
    finally:
        if file_fd is not None:
            os.close(file_fd)
        os.close(directory_fd)
        os.close(root_fd)


if __name__ == '__main__':
    try:
        if len(sys.argv) != 5 or sys.argv[1] not in ('write', 'verify'):
            raise ValueError('Invalid request')
        result = store(sys.argv[2], sys.argv[3], sys.argv[4], sys.stdin.buffer if sys.argv[1] == 'write' else None)
        print(json.dumps(result))
    except Exception:
        print('Private image storage could not be verified.', file=sys.stderr)
        sys.exit(1)
