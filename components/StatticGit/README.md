# StatticGit

PHP 8.4 Git server substrate copied from `beeper/stattic`'s `packages/php-git` package.

This component intentionally lives beside, rather than inside, the upstream WordPress Git component. That keeps the fork easy to update from upstream while giving the PHP Git Server app production-shaped receive-pack, upload-pack, ref transaction, quarantine, and Git LFS primitives.
