# phore-filesystem

[![Actions Status](https://github.com/phore/phore-filesystem/workflows/tests/badge.svg)](https://github.com/phore/phore-filesystem/actions)


File access functions

## Version 2

Version 2 requires **PHP 8.5 or newer** and introduces explicit filesystem security policies. New filesystem entry points follow symbolic links by default, matching normal filesystem behavior. With `rootDir` set, resolved symlink targets must stay inside that root. Root-bound objects carry their security context through derived files, directories, walks and streams.

The current v1 release line remains `v1.1.x`; this pull request prepares `v2.0.0`.


- Working with sub-paths 
- Checking symbolic links


## Installation

```
composer require phore/filesystem:^2.0
```


## Security-first usage

```php
$root = phore_dir('/srv/site/docs', [
    'rootDir' => '/srv/site/docs',
]);

$page = $root->withSubPath('index.md')->asFile();
echo $page->get_contents();
```

The default is `followSymlinks=true`. Set `rootDir` when access must stay inside a bounded tree; symlinks may then be followed only when their resolved target remains inside that root. Use `followSymlinks=false` for an explicit no-symlink policy.

## General usage

```php
echo phore_uri("/tmp/some.file")->withDirName();
```

will result in

```
/tmp
```

## Subpath

```php
echo phore_uri("/tmp")->withSubPath("./some/other/file")
```

```
/tmp/some/other/file
```

## Assertions

```php
phore_uri("/tmp")->assertIsFile()->assertIsWritable();
```

## Writing files

```php
$file = phore_file('/var/lib/app/status.txt');
$file->set_contents('starting');
$file->set_contents('ready', atomic: true, ifChanged: true);
```

The parent directory must exist. Both flags default to `false` and can be
used independently. The method returns the same file object for chaining.

| Option | Effect |
| --- | --- |
| `atomic: true` | Write and sync a temporary sibling, then replace the target with one rename. Readers opening the path see either the old or the complete new content. |
| `ifChanged: true` | Compare bytes under the lock and skip rewriting identical content, preserving the modification time. A missing file is created even for empty content. |

By default, writes lock and update the existing file in place, following
symlinks subject to the configured restrictions. Atomic writes instead lock
the parent directory, serializing atomic writers in that directory. Use a
trusted, readable and writable local directory supporting flock and rename.
Do not mix atomic replacements with concurrent in-place writes or appends
to the same path. They use different locks.

**Sensitive data:** Use atomic writes for secrets only in a directory
accessible exclusively to trusted processes. PHP creates the temporary
file with permissions determined by the process umask or inherited ACLs.
Before the writer applies `0600`, another process may be able to open the
empty file and later read the data through that handle. The final target's
permissions do not close this window. A single write can expose data.
Frequent writes give other processes more opportunities.

Atomic writes reject symlink targets and special files. Existing targets must
be writable. Owner, group and ordinary permission bits are preserved or the
write fails. New files use normal creation permissions subject to umask.
Open handles and other hard links still point to the old inode. ACLs, extended
attributes and special mode bits are not copied. Use in-place writes when
the inode must stay the same, for example for a bind-mounted file.

There is no fallback to truncating the target. Each target reserves one sibling named
`.phore-atomic-<SHA-256 of the target basename>.tmp`. Keep that namespace
free of application files. A normal failure removes the temporary file.
After a hard stop, the next atomic call for that target removes the leftover
under the directory lock, even when the content is unchanged. Recovery
requires an effective UID check (ext-posix). Links, non-regular files and
files owned by another user are left untouched and the write fails.
Atomic visibility does not guarantee persistence after power loss or enable
the separate `requireAtomicContainment` security policy.

## Ownership and write permissions

The following ownership methods belong to `PhoreFile`, not `PhoreUri`.

- `isOwnedBy(?int $uid = null): bool` checks whether an existing path belongs to the given UID.
- `assertOwnedBy(?int $uid = null): self` performs the same check and returns the object for fluent usage. On an ownership mismatch, it throws `FileAccessException` with the path, expected UID, actual owner UID and octal permissions.
- With `null`, both methods use the **effective process UID** from `posix_geteuid()`, not the PHP script owner's UID. If POSIX support is unavailable, pass an explicit UID; automatic UID detection otherwise throws an exception.

Both methods respect the bound filesystem restrictions. Missing or inaccessible paths can throw filesystem exceptions rather than returning `false`.

Ownership and writability are independent: a file owned by another user may still be writable. Use `isOwnedBy()` to decide whether to attempt an optional `chmod()`; skip that permission change for foreign-owned files without preventing permitted writes. Use `assertOwnedBy()` only when foreign ownership is an actual error. Ownership alone does not guarantee that `chmod()` will succeed.

`PhoreFile::assertWritable()` reports the path, octal permissions, owner UID, effective process UID and whether the process user owns the path when it is not writable. The actual write operation can still fail after a successful check; these checks do not provide atomic guarantees against concurrent filesystem changes.

## Reading YAML

```php
phore_uri("/tmp/somefile.yml")->assertFile()->get_yaml();
```

## Front matter files

Jekyll-style YAML front matter can be read together with the remaining content:

```php
$document = phore_file("post.md")->get_front_matter();
echo $document->header["title"];
echo $document->content;
```

Pass a class name to hydrate the header when `phore/hydrator` is installed:

```php
$document = phore_file("post.md")->get_front_matter(PostHeader::class);
echo $document->header->title;
```

Create or replace a front matter file with `put_front_matter()`:

```php
phore_file("post.md")->put_front_matter(
    new \Phore\FileSystem\FrontMatterFile(null, ["title" => "Example"], "Content")
);
```


## Tempoary Files

Will be unlinked when object destructs.

```
$file = new PhoreTempFile();
```
