"""Repair FeliTalk runtime ownership without following links or mount points.

Called by the root-owned release executor with validated production paths.
Tests use isolated temporary directories and the caller's own UID/GID.
"""

import os
import stat
import sys


def open_directory(path):
    if not os.path.isabs(path):
        raise ValueError("An absolute directory is required")
    fd = os.open("/", os.O_RDONLY | os.O_DIRECTORY)
    try:
        for part in path.split("/"):
            if not part:
                continue
            if part in (".", ".."):
                raise ValueError("Path traversal is not allowed")
            next_fd = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
            os.close(fd)
            fd = next_fd
        return fd
    except BaseException:
        os.close(fd)
        raise


def repair_tree(path, uid, gid, directory_mode, file_mode):
    fd = open_directory(path)
    try:
        device = os.fstat(fd).st_dev
        # fwalk retains directory FDs, including when a path is replaced during
        # traversal. File opens also refuse symlinks; chmod/chown operate on FDs.
        for _, directories, files, directory_fd in os.fwalk(".", dir_fd=fd, follow_symlinks=False):
            if os.fstat(directory_fd).st_dev != device:
                raise ValueError("Runtime storage must not cross mount points")
            for name in directories + files:
                if stat.S_ISLNK(os.stat(name, dir_fd=directory_fd, follow_symlinks=False).st_mode):
                    raise ValueError("A runtime subtree contains a symlink")
            os.fchown(directory_fd, uid, gid)
            os.fchmod(directory_fd, directory_mode)
            for name in files:
                file_fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=directory_fd)
                try:
                    info = os.fstat(file_fd)
                    if not stat.S_ISREG(info.st_mode) or info.st_dev != device or info.st_nlink != 1:
                        raise ValueError("Unexpected special file, mount or hard link in runtime storage")
                    os.fchown(file_fd, uid, gid)
                    os.fchmod(file_fd, file_mode)
                finally:
                    os.close(file_fd)
    finally:
        os.close(fd)


def repair(release, storage, uid, gid):
    release_fd = open_directory(release)
    try:
        os.fchmod(release_fd, 0o755)
    finally:
        os.close(release_fd)
    repair_tree(release + "/bootstrap/cache", uid, gid, 0o2770, 0o660)
    for subtree in ("app/private", "app/public", "framework", "logs"):
        # The executor creates the parent directories before this call. Never
        # create/chown an arbitrary parent through a deploy-controlled symlink.
        public = subtree == "app/public"
        repair_tree(storage + "/" + subtree, uid, gid, 0o755 if public else 0o750, 0o644 if public else 0o640)


if __name__ == "__main__":
    repair(sys.argv[1], sys.argv[2], int(sys.argv[3]), int(sys.argv[4]))
