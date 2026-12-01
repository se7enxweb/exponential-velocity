<?php
/**
 * The build label of a source checkout comes from its .git files, with no git
 * process (Q_WebServer_GitHead): a server start ran git rev-parse, git status
 * and git describe, and on a loaded node those took minutes, so an instance
 * missed its readiness time. Checks a detached HEAD at an annotated packed
 * tag (the highest release wins, 10 after 9), a branch with a loose ref and
 * no tag, a lightweight loose tag, a worktree's .git file, no .git at all,
 * and that a server start runs no git at all.
 *
 *   php tests/unit-git-head.php
 */

$root = dirname(__DIR__);
require $root . '/src/Q/WebServer/GitHead.php';

$pass = 0;
$fail = 0;
function check($what, $ok)
{
	global $pass, $fail;
	if ($ok) { ++$pass; return; }
	++$fail;
	echo "  FAIL  $what\n";
}

$tmp = sys_get_temp_dir() . '/qbix-unit-git-head-' . getmypid();
$a = str_repeat('a', 40);
$b = str_repeat('b', 40);
$t1 = str_repeat('1', 40);
$t2 = str_repeat('2', 40);

// Detached HEAD (a release checkout) at two annotated packed tags and one other tag.
@mkdir("$tmp/rel/.git/refs/tags", 0777, true);
file_put_contents("$tmp/rel/.git/HEAD", "$a\n");
file_put_contents("$tmp/rel/.git/packed-refs", "# pack-refs with: peeled fully-peeled sorted \n"
	. "$t1 refs/tags/v0.0.4.10\n^$a\n$t2 refs/tags/v0.0.4.9\n^$a\n$b refs/tags/v0.0.4.8\n$b refs/heads/main\n");
check('detached HEAD at annotated packed tags: the commit and the highest release (10 after 9)',
	Q_WebServer_GitHead::read("$tmp/rel") === array('aaaaaaa', 'v0.0.4.10'));

// A branch: HEAD names a loose ref; no tag at its commit.
@mkdir("$tmp/dev/.git/refs/heads", 0777, true);
file_put_contents("$tmp/dev/.git/HEAD", "ref: refs/heads/main\n");
file_put_contents("$tmp/dev/.git/refs/heads/main", "$b\n");
file_put_contents("$tmp/dev/.git/packed-refs", "$t1 refs/tags/v0.0.4.82\n^$a\n");
check('a branch with a loose ref: its commit, no release tag', Q_WebServer_GitHead::read("$tmp/dev") === array('bbbbbbb', ''));

// The branch only in packed-refs, and a lightweight loose tag at its commit.
@mkdir("$tmp/pk/.git/refs/tags", 0777, true);
file_put_contents("$tmp/pk/.git/HEAD", "ref: refs/heads/main\n");
file_put_contents("$tmp/pk/.git/packed-refs", "$b refs/heads/main\n");
file_put_contents("$tmp/pk/.git/refs/tags/v0.0.4.83", "$b\n");
check('a packed branch and a lightweight loose tag', Q_WebServer_GitHead::read("$tmp/pk") === array('bbbbbbb', 'v0.0.4.83'));

// A worktree: .git is a file naming the git directory, refs in its common directory.
@mkdir("$tmp/wt", 0777, true);
@mkdir("$tmp/pk/.git/worktrees/wt", 0777, true);
file_put_contents("$tmp/wt/.git", "gitdir: $tmp/pk/.git/worktrees/wt\n");
file_put_contents("$tmp/pk/.git/worktrees/wt/HEAD", "$b\n");
file_put_contents("$tmp/pk/.git/worktrees/wt/commondir", "../..\n");
check('a worktree reads its HEAD and the common refs', Q_WebServer_GitHead::read("$tmp/wt") === array('bbbbbbb', 'v0.0.4.83'));

check('no .git: nothing known', Q_WebServer_GitHead::read("$tmp/none") === array('', ''));

// This checkout, against git itself (when git is there).
if (is_dir("$root/.git") && trim((string) @shell_exec('command -v git 2>/dev/null')) !== '') {
	$sha = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse HEAD 2>/dev/null'));
	$r = Q_WebServer_GitHead::read($root);
	check('this checkout: the same commit git names', $sha === '' || $r[0] === substr($sha, 0, 7));
}

// A server start (--version is enough to run the label code) runs no git: a PATH whose git fails the test.
@mkdir("$tmp/bin", 0777, true);
file_put_contents("$tmp/bin/git", "#!/bin/sh\necho \"\$*\" >> $tmp/git-called\nexit 1\n");
chmod("$tmp/bin/git", 0755);
if (DIRECTORY_SEPARATOR === '/' && is_dir("$root/.git")) {
	shell_exec('PATH=' . escapeshellarg("$tmp/bin:" . getenv('PATH')) . ' ' . escapeshellarg(PHP_BINARY) . ' '
		. escapeshellarg("$root/sbin/qbixserver.php") . ' --version >/dev/null 2>&1');
	// --version prints the commit date (git log, asked by --version alone); the start itself asks git nothing.
	check('a server start asks git for no commit, status or tag', !preg_match('/rev-parse|status|describe/', (string) @file_get_contents("$tmp/git-called")));
}

shell_exec('rm -rf ' . escapeshellarg($tmp));
echo "\n";
if ($fail === 0) { printf("  PASS - %d case(s)\n\n", $pass); exit(0); }
printf("  FAIL - %d of %d\n\n", $fail, $pass + $fail);
exit(1);
