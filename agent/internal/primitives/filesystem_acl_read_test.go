//go:build linux

package primitives

import (
	"context"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"testing"

	"golang.org/x/sys/unix"

	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/api"
)

const backupUID = 33

// tree builds the fixture below a fresh root:
//
//	root/          0750
//	  a.txt        0640
//	  fifo
//	  sub/         0750
//	    b.bin      0750
//	    link     -> outside/secret
//	    deeper/    0750
//	      c.txt    0600
//
// outside/secret must never be touched.
func tree(t *testing.T) (root, outside string) {
	t.Helper()
	base := tempDir(t)
	root, outside = filepath.Join(base, "root"), filepath.Join(base, "outside")
	for _, dir := range []string{root, outside, filepath.Join(root, "sub"), filepath.Join(root, "sub", "deeper")} {
		if err := os.Mkdir(dir, 0o750); err != nil {
			t.Fatal(err)
		}
		os.Chmod(dir, 0o750)
	}
	files := map[string]os.FileMode{"root/a.txt": 0o640, "root/sub/b.bin": 0o750, "root/sub/deeper/c.txt": 0o600, "outside/secret": 0o600}
	for name, mode := range files {
		if err := os.WriteFile(filepath.Join(base, name), []byte(name), mode); err != nil {
			t.Fatal(err)
		}
		os.Chmod(filepath.Join(base, name), mode)
	}
	if err := os.Symlink(filepath.Join(outside, "secret"), filepath.Join(root, "sub", "link")); err != nil {
		t.Fatal(err)
	}
	if err := unix.Mkfifo(filepath.Join(root, "fifo"), 0o600); err != nil {
		t.Fatal(err)
	}
	return root, outside
}

func aclPolicy(root string, extra ...string) string {
	return "version: 1\npaths:\n" +
		"  data:\n    root: " + root + "\n    recursive: true\n" +
		"  flat:\n    root: " + root + "\n" +
		strings.Join(extra, "") +
		"principals:\n  backup:\n    uid: 33\n    gid: 33\n"
}

func aclStep(pathAlias string, relative ...string) string {
	step := `{"primitive":"filesystem.acl.read","pathAlias":"` + pathAlias + `","principalAlias":"backup"`
	if len(relative) > 0 {
		step += `,"relativePath":"` + relative[0] + `"`
	}
	return step + "}"
}

// userPerm returns the named-user ACL permission of uid on path.
func userPerm(t *testing.T, path string, uid uint32) (uint16, bool) {
	t.Helper()
	fd, err := unix.Open(path, unix.O_RDONLY|unix.O_NONBLOCK|unix.O_NOFOLLOW|unix.O_CLOEXEC, 0)
	if err != nil {
		t.Fatal(err)
	}
	defer unix.Close(fd)
	var st unix.Stat_t
	unix.Fstat(fd, &st)
	acl, err := readACL(fd, st.Mode)
	if err != nil {
		t.Fatal(err)
	}
	for _, entry := range acl {
		if entry.tag == aclUser && entry.id == uid {
			return entry.perm, true
		}
	}
	return 0, false
}

// readableAs opens relative below root with the principal's identity.
func readableAs(t *testing.T, root, relative string) error {
	t.Helper()
	rootfd, err := openRoot(root)
	if err != nil {
		t.Fatal(err)
	}
	defer unix.Close(rootfd)
	return asPrincipal(principalEntry{UID: backupUID, GID: backupUID}, false, func() error {
		fd, err := openBeneath(rootfd, relative, readFlags)
		if err == nil {
			unix.Close(fd)
		}
		return err
	})
}

func TestACLGrantsReadAndSearchRecursively(t *testing.T) {
	root, outside := tree(t)
	h := newHarness(t, aclPolicy(root))
	for _, relative := range []string{"a.txt", "sub/deeper/c.txt"} {
		if err := readableAs(t, root, relative); !errors.Is(err, unix.EACCES) {
			t.Fatalf("%s must not be readable before the grant: %v", relative, err)
		}
	}

	result := h.run(context.Background(), aclStep("data"))
	expect(t, result, "succeeded", "ok")
	want := map[string]uint16{".": 5, "a.txt": 4, "sub": 5, "sub/b.bin": 4, "sub/deeper": 5}
	for relative, perm := range want {
		if got, ok := userPerm(t, filepath.Join(root, relative), backupUID); !ok || got != perm {
			t.Errorf("%s: user 33 has %o (%v), want %o", relative, got, ok, perm)
		}
		if err := readableAs(t, root, relative); err != nil {
			t.Errorf("%s is not readable as the principal: %v", relative, err)
		}
	}
	// c.txt is private (0600): a named entry would show as group read
	if _, ok := userPerm(t, filepath.Join(root, "sub", "deeper", "c.txt"), backupUID); ok {
		t.Error("the private sub/deeper/c.txt was granted")
	}
	if report := onlyReport(t, result); report.Visited != 6 || report.Changed != 5 || report.Skipped != 1 ||
		!reflect.DeepEqual(report.Paths, []string{"sub/deeper/c.txt"}) {
		t.Errorf("unexpected report %+v", report)
	}
	if _, ok := userPerm(t, filepath.Join(outside, "secret"), backupUID); ok {
		t.Fatal("the symlink target outside the root was changed")
	}
}

func TestACLIsIdempotentAndKeepsExistingEntries(t *testing.T) {
	root, _ := tree(t)
	file := filepath.Join(root, "a.txt")
	fd, _ := unix.Open(file, unix.O_RDONLY, 0)
	other := accessACL{{tag: aclUserObj, perm: 6, id: aclUndefined}, {tag: aclUser, perm: 6, id: 1000},
		{tag: aclGroupObj, perm: 4, id: aclUndefined}, {tag: aclMask, perm: 6, id: aclUndefined}, {tag: aclOther, perm: 0, id: aclUndefined}}
	if err := unix.Fsetxattr(fd, aclXattr, other.encode(), 0); err != nil {
		t.Fatalf("the test file system needs POSIX ACLs: %v", err)
	}
	unix.Close(fd)
	h := newHarness(t, aclPolicy(root))

	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
	var first, second unix.Stat_t
	unix.Stat(file, &first)
	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
	unix.Stat(file, &second)
	if first.Ctim != second.Ctim {
		t.Fatal("a repeated grant must not rewrite an unchanged ACL")
	}
	if perm, ok := userPerm(t, file, 1000); !ok || perm != 6 {
		t.Fatal("an existing named entry was lost")
	}
}

func TestACLWithoutRecursionOrOnARelativePathTouchesOnlyTheTarget(t *testing.T) {
	root, _ := tree(t)
	h := newHarness(t, aclPolicy(root))

	expect(t, h.run(context.Background(), aclStep("flat")), "succeeded", "ok")
	expect(t, h.run(context.Background(), aclStep("flat", "sub/b.bin")), "succeeded", "ok")
	for relative, granted := range map[string]bool{".": true, "sub/b.bin": true, "a.txt": false, "sub": false} {
		if _, ok := userPerm(t, filepath.Join(root, relative), backupUID); ok != granted {
			t.Errorf("%s granted=%v", relative, ok)
		}
	}
}

func TestACLRefusesSymlinksMagicLinksAndEscapes(t *testing.T) {
	root, outside := tree(t)
	if err := os.Symlink(outside, filepath.Join(root, "escape")); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(root, filepath.Join(filepath.Dir(root), "rootlink")); err != nil {
		t.Fatal(err)
	}
	extra := "  linked:\n    root: " + filepath.Join(filepath.Dir(root), "rootlink") + "\n" +
		"  magic:\n    root: /proc/1/root\n" +
		"  proc:\n    root: /proc/1\n"
	h := newHarness(t, aclPolicy(root, extra))

	expect(t, h.run(context.Background(), aclStep("data", "sub/link")), "failed", codePolicy, "symlink")
	expect(t, h.run(context.Background(), aclStep("data", "escape/secret")), "failed", codePolicy, "symlink")
	expect(t, h.run(context.Background(), aclStep("linked")), "failed", codePolicy, "symlink")
	expect(t, h.run(context.Background(), aclStep("magic")), "failed", codePolicy, "symlink")
	expect(t, h.run(context.Background(), aclStep("proc", "cwd")), "failed", codePolicy, "symlink")
	expect(t, h.run(context.Background(), aclStep("data", "missing")), "failed", codeVerification, "no such file")
	if _, ok := userPerm(t, filepath.Join(outside, "secret"), backupUID); ok {
		t.Fatal("a refused target was changed")
	}
}

func TestACLWalkLimitsAndHardLinksFailClosed(t *testing.T) {
	root, _ := tree(t)
	extra := "  tiny:\n    root: " + root + "\n    recursive: true\n    maxEntries: 3\n" +
		"  shallow:\n    root: " + root + "\n    recursive: true\n    maxDepth: 1\n"
	h := newHarness(t, aclPolicy(root, extra))
	expect(t, h.run(context.Background(), aclStep("tiny")), "failed", codeVerification, "walk limit exceeded")
	expect(t, h.run(context.Background(), aclStep("shallow")), "failed", codeVerification, "deeper than 1")

	// a.txt may already be granted by the runs above; link a fresh,
	// unreadable file instead
	secret := filepath.Join(root, "secret.txt")
	if err := os.WriteFile(secret, []byte("secret"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.Link(secret, filepath.Join(root, "sub", "secret-link.txt")); err != nil {
		t.Fatal(err)
	}
	expect(t, h.run(context.Background(), aclStep("data")), "failed", codeVerification, "hard-linked")
}

// TestACLNeverEscapesThroughAConcurrentSymlinkSwap swaps a directory of the
// tree with a symlink to the outside while grants run.
func TestACLNeverEscapesThroughAConcurrentSymlinkSwap(t *testing.T) {
	root, outside := tree(t)
	h := newHarness(t, aclPolicy(root))
	stop := swapper(t, filepath.Join(root, "sub"), outside)
	for i := 0; i < 100; i++ {
		result := h.run(context.Background(), aclStep("data"))
		if result.Outcome == "failed" && result.ResultCode != codePolicy && result.ResultCode != codeVerification {
			t.Fatalf("unexpected result %+v", result)
		}
	}
	if stop() == 0 {
		t.Fatal("the swapper never swapped")
	}
	if _, ok := userPerm(t, filepath.Join(outside, "secret"), backupUID); ok {
		t.Fatal("the grant escaped through a swapped symlink")
	}
	if _, ok := userPerm(t, outside, backupUID); ok {
		t.Fatal("the grant escaped to the outside directory")
	}
}

// swapper repeatedly replaces dir by a symlink to target and back until the
// returned stop function is called; stop reports the number of swaps.
func swapper(t *testing.T, dir, target string) func() int {
	t.Helper()
	parked := dir + ".parked"
	var done atomic.Bool
	var swaps atomic.Int32
	var wg sync.WaitGroup
	wg.Add(1)
	go func() {
		defer wg.Done()
		for !done.Load() {
			if os.Rename(dir, parked) == nil && os.Symlink(target, dir) == nil {
				swaps.Add(1)
				os.Remove(dir)
			}
			os.Rename(parked, dir)
		}
	}()
	return func() int {
		done.Store(true)
		wg.Wait()
		return int(swaps.Load())
	}
}

// TestACLSkipsAHardLinkThePrincipalCanAlreadyRead leaves a hard-linked
// file untouched when its existing permissions already let the principal
// read it, and still grants the rest of the tree.
func TestACLSkipsAHardLinkThePrincipalCanAlreadyRead(t *testing.T) {
	root, _ := tree(t)
	public := filepath.Join(root, "public.txt")
	if err := os.WriteFile(public, []byte("public"), 0o644); err != nil {
		t.Fatal(err)
	}
	os.Chmod(public, 0o644)
	if err := os.Link(public, filepath.Join(root, "sub", "public-link.txt")); err != nil {
		t.Fatal(err)
	}
	var before, after unix.Stat_t
	unix.Stat(public, &before)
	h := newHarness(t, aclPolicy(root))

	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
	unix.Stat(public, &after)
	if before.Ctim != after.Ctim {
		t.Fatal("the ACL of a hard-linked file was rewritten")
	}
	if _, ok := userPerm(t, public, backupUID); ok {
		t.Fatal("a hard-linked file got a named entry")
	}
	for _, relative := range []string{"public.txt", "sub/public-link.txt", "a.txt", "sub/deeper"} {
		if err := readableAs(t, root, relative); err != nil {
			t.Errorf("%s is not readable as the principal: %v", relative, err)
		}
	}
}

func TestACLSkipsAHardLinkReadableThroughANamedEntry(t *testing.T) {
	root, _ := tree(t)
	file := filepath.Join(root, "a.txt")
	fd, _ := unix.Open(file, unix.O_RDONLY, 0)
	granted := accessACL{{tag: aclUserObj, perm: 6, id: aclUndefined}, {tag: aclUser, perm: 4, id: backupUID},
		{tag: aclGroupObj, perm: 4, id: aclUndefined}, {tag: aclMask, perm: 4, id: aclUndefined}, {tag: aclOther, perm: 0, id: aclUndefined}}
	if err := unix.Fsetxattr(fd, aclXattr, granted.encode(), 0); err != nil {
		t.Fatalf("the test file system needs POSIX ACLs: %v", err)
	}
	unix.Close(fd)
	if err := os.Link(file, filepath.Join(root, "sub", "a-link.txt")); err != nil {
		t.Fatal(err)
	}
	h := newHarness(t, aclPolicy(root))

	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
}

func TestACLHardLinkThePrincipalCannotReadStillFails(t *testing.T) {
	root, _ := tree(t)
	if err := os.Link(filepath.Join(root, "sub", "deeper", "c.txt"), filepath.Join(root, "c-link.txt")); err != nil {
		t.Fatal(err)
	}
	h := newHarness(t, aclPolicy(root))

	expect(t, h.run(context.Background(), aclStep("data")), "failed", codeVerification,
		"hard-linked file the principal cannot read")
	if _, ok := userPerm(t, filepath.Join(root, "c-link.txt"), backupUID); ok {
		t.Fatal("a hard-linked file was changed")
	}
}

// TestCanReadEvaluatesTheACLLikeTheKernel follows the POSIX access check:
// owner, named user (masked), owning or named group (masked), other.
func TestCanReadEvaluatesTheACLLikeTheKernel(t *testing.T) {
	const uid, gid = 33, 33
	entry := func(tag uint16, perm uint16, id uint32) aclEntry { return aclEntry{tag: tag, perm: perm, id: id} }
	base := func(owner, group, other uint16, more ...aclEntry) accessACL {
		return append(accessACL{entry(aclUserObj, owner, aclUndefined), entry(aclGroupObj, group, aclUndefined),
			entry(aclOther, other, aclUndefined)}, more...)
	}
	cases := []struct {
		name         string
		acl          accessACL
		owner, group uint32
		want         bool
	}{
		{"other may read", base(6, 0, 4), 0, 0, true},
		{"nobody else may read", base(6, 4, 0), 0, 0, false},
		{"owner bits decide for the owner", base(0, 4, 4), uid, 0, false},
		{"owner may read", base(4, 0, 0), uid, 0, true},
		{"named user", base(6, 0, 0, entry(aclUser, 4, uid), entry(aclMask, 4, aclUndefined)), 0, 0, true},
		{"named user masked", base(6, 0, 4, entry(aclUser, 4, uid), entry(aclMask, 0, aclUndefined)), 0, 0, false},
		{"owning group", base(6, 4, 0), 0, gid, true},
		{"owning group decides over other", base(6, 0, 4), 0, gid, false},
		{"owning group masked", base(6, 4, 0, entry(aclMask, 0, aclUndefined)), 0, gid, false},
		{"named group", base(6, 0, 0, entry(aclGroup, 4, gid), entry(aclMask, 4, aclUndefined)), 0, 0, true},
		{"named group decides over other", base(6, 0, 4, entry(aclGroup, 0, gid), entry(aclMask, 4, aclUndefined)), 0, 0, false},
		{"another named user does not count", base(6, 0, 0, entry(aclUser, 4, 1000), entry(aclMask, 4, aclUndefined)), 0, 0, false},
	}
	for _, c := range cases {
		st := &unix.Stat_t{Uid: c.owner, Gid: c.group}
		if got := c.acl.canRead(st, uid, gid); got != c.want {
			t.Errorf("%s: canRead = %v, want %v", c.name, got, c.want)
		}
	}
}

// flatTree builds root/ (0750) with the given files and directories below
// it; names ending in "/" are directories.
func flatTree(t *testing.T, entries map[string]os.FileMode) string {
	t.Helper()
	root := filepath.Join(tempDir(t), "root")
	if err := os.Mkdir(root, 0o750); err != nil {
		t.Fatal(err)
	}
	os.Chmod(root, 0o750)
	names := make([]string, 0, len(entries))
	for name := range entries {
		names = append(names, name)
	}
	sort.Strings(names)
	for _, name := range names {
		path := filepath.Join(root, name)
		mode := entries[name]
		if strings.HasSuffix(name, "/") {
			if err := os.Mkdir(path, mode); err != nil {
				t.Fatal(err)
			}
		} else if err := os.WriteFile(path, []byte(name), mode); err != nil {
			t.Fatal(err)
		}
		os.Chmod(path, mode)
	}
	return root
}

func aclStepWith(pathAlias, extra string) string {
	return `{"primitive":"filesystem.acl.read","pathAlias":"` + pathAlias + `","principalAlias":"backup"` + extra + "}"
}

func modeOf(t *testing.T, path string) os.FileMode {
	t.Helper()
	info, err := os.Lstat(path)
	if err != nil {
		t.Fatal(err)
	}
	return info.Mode().Perm()
}

func hasACL(t *testing.T, path string) bool {
	t.Helper()
	_, err := unix.Lgetxattr(path, aclXattr, make([]byte, maxACLBytes))
	if errors.Is(err, unix.ENODATA) {
		return false
	}
	if err != nil {
		t.Fatal(err)
	}
	return true
}

func onlyReport(t *testing.T, result api.CompletionResult) api.StepReport {
	t.Helper()
	return onlyReportOf(t, result, "filesystem.acl.read")
}

func onlyReportOf(t *testing.T, result api.CompletionResult, primitive string) api.StepReport {
	t.Helper()
	if len(result.StepReports) != 1 {
		t.Fatalf("expected one step report, got %+v", result.StepReports)
	}
	report := result.StepReports[0]
	if report.Step != 1 || report.Primitive != primitive {
		t.Fatalf("unexpected report header %+v", report)
	}
	return report
}

func TestAclReadSkipsPrivateFile(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"key": 0o600})
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStep("data"))
	expect(t, result, "succeeded", "ok")
	key := filepath.Join(root, "key")
	if mode := modeOf(t, key); mode != 0o600 {
		t.Fatalf("mode of key is %o, want 600", mode)
	}
	if hasACL(t, key) {
		t.Fatal("a private file got an ACL")
	}
	report := onlyReport(t, result)
	if report.Skipped != 1 || report.Visited != 2 || report.Changed != 1 || report.ModeChanged != 0 || report.DryRun {
		t.Fatalf("unexpected report %+v", report)
	}
	if !reflect.DeepEqual(report.Paths, []string{"key"}) {
		t.Fatalf("paths %q, want [key]", report.Paths)
	}
}

func TestAclReadSkipsPrivateDirectorySubtree(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"dir/": 0o700, "dir/file": 0o640})
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStep("data"))
	expect(t, result, "succeeded", "ok")
	for _, relative := range []string{"dir", "dir/file"} {
		if hasACL(t, filepath.Join(root, relative)) {
			t.Fatalf("%s below a skipped directory got an ACL", relative)
		}
	}
	if mode := modeOf(t, filepath.Join(root, "dir")); mode != 0o700 {
		t.Fatalf("mode of dir is %o, want 700", mode)
	}
	report := onlyReport(t, result)
	if report.Skipped != 1 || report.Visited != 2 || !reflect.DeepEqual(report.Paths, []string{"dir/"}) {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclReadGrantsGroupReadableWithoutModeChange(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"a": 0o640})
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStep("data"))
	expect(t, result, "succeeded", "ok")
	file := filepath.Join(root, "a")
	if perm, ok := userPerm(t, file, backupUID); !ok || perm != aclPermRead {
		t.Fatalf("user 33 has %o (%v), want r--", perm, ok)
	}
	if mode := modeOf(t, file); mode != 0o640 {
		t.Fatalf("mode of a is %o, want 640", mode)
	}
	if err := readableAs(t, root, "a"); err != nil {
		t.Fatalf("a is not readable as the principal: %v", err)
	}
	report := onlyReport(t, result)
	if report.Visited != 2 || report.Changed != 2 || report.Skipped != 0 || len(report.Paths) != 0 {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclReadWidenModeKeepsOldBehaviour(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"key": 0o600, "dir/": 0o700, "dir/file": 0o600})
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStepWith("data", `,"widenMode":true`))
	expect(t, result, "succeeded", "ok")
	want := map[string]os.FileMode{"key": 0o640, "dir": 0o750, "dir/file": 0o640}
	for relative, mode := range want {
		if got := modeOf(t, filepath.Join(root, relative)); got != mode {
			t.Errorf("mode of %s is %o, want %o", relative, got, mode)
		}
		if _, ok := userPerm(t, filepath.Join(root, relative), backupUID); !ok {
			t.Errorf("%s has no entry for user 33", relative)
		}
		if err := readableAs(t, root, relative); err != nil {
			t.Errorf("%s is not readable as the principal: %v", relative, err)
		}
	}
	report := onlyReport(t, result)
	if report.Visited != 4 || report.Changed != 4 || report.ModeChanged != 3 || report.Skipped != 0 || len(report.Paths) != 0 {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclReadDryRunWritesNothing(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"a": 0o640, "key": 0o600})
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStepWith("flat", `,"relativePath":"a","dryRun":true`),
		aclStepWith("flat", `,"relativePath":"key","dryRun":true`))
	expect(t, result, "succeeded", "ok")
	for _, relative := range []string{".", "a", "key"} {
		if hasACL(t, filepath.Join(root, relative)) {
			t.Fatalf("a dry run wrote an ACL on %s", relative)
		}
	}
	if len(result.StepReports) != 2 {
		t.Fatalf("expected two step reports, got %+v", result.StepReports)
	}
	granted, skipped := result.StepReports[0], result.StepReports[1]
	if !granted.DryRun || granted.Visited != 1 || granted.Changed != 1 || granted.Skipped != 0 {
		t.Fatalf("unexpected report %+v", granted)
	}
	if !skipped.DryRun || skipped.Step != 2 || skipped.Changed != 0 || skipped.Skipped != 1 || !reflect.DeepEqual(skipped.Paths, []string{"key"}) {
		t.Fatalf("unexpected report %+v", skipped)
	}
}

func TestAclReadReportsAtMost50Paths(t *testing.T) {
	entries := map[string]os.FileMode{}
	for i := 0; i < 60; i++ {
		entries[fmt.Sprintf("key-%02d", i)] = 0o600
	}
	root := flatTree(t, entries)
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStep("data"))
	expect(t, result, "succeeded", "ok")
	report := onlyReport(t, result)
	if report.Skipped != 60 || len(report.Paths) != 50 {
		t.Fatalf("skipped %d with %d paths, want 60 with 50", report.Skipped, len(report.Paths))
	}
}

func TestAclReadReportsWhatItCountedWhenTheWalkFails(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"a": 0o640, "b/": 0o750, "b/c": 0o640})
	h := newHarness(t, aclPolicy(root, "  tiny:\n    root: "+root+"\n    recursive: true\n    maxEntries: 3\n"))

	result := h.run(context.Background(), aclStep("tiny"))
	expect(t, result, "failed", codeVerification, "walk limit exceeded")
	if report := onlyReport(t, result); report.Visited != 3 || report.Changed != 3 {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclReadDoesNotSkipWhatThePrincipalCanAlreadyRead(t *testing.T) {
	// other may read and search: a named entry would widen the visible
	// mode, but the principal needs none
	root := flatTree(t, map[string]os.FileMode{"public": 0o604, "open/": 0o705})
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStep("data"))
	expect(t, result, "succeeded", "ok")
	for relative, mode := range map[string]os.FileMode{"public": 0o604, "open": 0o705} {
		if got := modeOf(t, filepath.Join(root, relative)); got != mode {
			t.Errorf("mode of %s is %o, want %o", relative, got, mode)
		}
		if hasACL(t, filepath.Join(root, relative)) {
			t.Errorf("%s got an ACL", relative)
		}
	}
	if report := onlyReport(t, result); report.Skipped != 0 || report.Visited != 3 {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclReadExecutableReadableViaOtherIsUnchanged(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"tool": 0o744})
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStep("data"))
	expect(t, result, "succeeded", "ok")
	// files get read only: the mask r-- keeps the visible group bits of
	// 0744, so the entry is added and the file is neither skipped nor
	// widened (with r-x it was skipped although other may read it)
	tool := filepath.Join(root, "tool")
	if perm, ok := userPerm(t, tool, backupUID); !ok || perm != aclPermRead {
		t.Fatalf("user 33 has %o (%v), want r--", perm, ok)
	}
	if mode := modeOf(t, tool); mode != 0o744 {
		t.Fatalf("mode of tool is %o, want 744", mode)
	}
	if report := onlyReport(t, result); report.Skipped != 0 || report.Visited != 2 || report.Changed != 2 || report.ModeChanged != 0 || len(report.Paths) != 0 {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclReadExecutableGroupReadableGetsReadOnly(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"tool": 0o740})
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), aclStep("data"))
	expect(t, result, "succeeded", "ok")
	tool := filepath.Join(root, "tool")
	if perm, ok := userPerm(t, tool, backupUID); !ok || perm != aclPermRead {
		t.Fatalf("user 33 has %o (%v), want r--", perm, ok)
	}
	if mode := modeOf(t, tool); mode != 0o740 {
		t.Fatalf("mode of tool is %o, want 740", mode)
	}
	if report := onlyReport(t, result); report.Skipped != 0 || report.Changed != 2 {
		t.Fatalf("unexpected report %+v", report)
	}
}
