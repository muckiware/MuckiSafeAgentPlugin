//go:build linux

package primitives

import (
	"bytes"
	"context"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"testing"

	"golang.org/x/sys/unix"
)

const aclDefaultXattr = "system.posix_acl_default"

func revokeStep(pathAlias, extra string) string {
	return `{"primitive":"filesystem.acl.revoke","pathAlias":"` + pathAlias + `","principalAlias":"backup"` + extra + "}"
}

// withEntries builds an access ACL from the base permissions and the given
// named and mask entries.
func withEntries(owner, group, other uint16, more ...aclEntry) accessACL {
	return append(accessACL{{tag: aclUserObj, perm: owner, id: aclUndefined}, {tag: aclGroupObj, perm: group, id: aclUndefined},
		{tag: aclOther, perm: other, id: aclUndefined}}, more...)
}

func namedUser(uid uint32, perm uint16) aclEntry { return aclEntry{tag: aclUser, perm: perm, id: uid} }
func namedGroup(gid uint32, perm uint16) aclEntry {
	return aclEntry{tag: aclGroup, perm: perm, id: gid}
}
func maskOf(perm uint16) aclEntry { return aclEntry{tag: aclMask, perm: perm, id: aclUndefined} }

// setXattr writes an ACL xattr on path; the kernel shows an access ACL's
// mask as the group bits of the mode.
func setXattr(t *testing.T, path, name string, acl accessACL) {
	t.Helper()
	if err := unix.Lsetxattr(path, name, acl.encode(), 0); err != nil {
		t.Fatalf("the test file system needs POSIX ACLs: %v", err)
	}
}

func xattrOf(t *testing.T, path, name string) []byte {
	t.Helper()
	raw := make([]byte, maxACLBytes)
	n, err := unix.Lgetxattr(path, name, raw)
	if err != nil {
		t.Fatalf("%s of %s: %v", name, path, err)
	}
	return raw[:n]
}

func TestAclRevokeRestoresPrivateMode(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"key": 0o600})
	key := filepath.Join(root, "key")
	setXattr(t, key, aclXattr, withEntries(6, 0, 0, namedUser(backupUID, 4), maskOf(4)))
	if mode := modeOf(t, key); mode != 0o640 {
		t.Fatalf("fixture: mode of key is %o, want 640", mode)
	}
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), revokeStep("data", ""))
	expect(t, result, "succeeded", "ok")
	if mode := modeOf(t, key); mode != 0o600 {
		t.Fatalf("mode of key is %o, want 600", mode)
	}
	if hasACL(t, key) {
		t.Fatal("the access ACL of key was not removed")
	}
	report := onlyReportOf(t, result, "filesystem.acl.revoke")
	if report.DryRun || report.Visited != 2 || report.Changed != 1 || report.ModeChanged != 1 || report.ForeignKept != 0 || report.Skipped != 0 {
		t.Fatalf("unexpected report %+v", report)
	}
	if !reflect.DeepEqual(report.Paths, []string{"key"}) {
		t.Fatalf("paths %q, want [key]", report.Paths)
	}
}

// TestAclRevokeNeverWidensANarrowedMask grants, narrows the mode by hand
// (chmod narrows the mask, the group bits show it) and revokes: the group
// bits become group:: AND the old mask, so the hand narrowing stays.
func TestAclRevokeNeverWidensANarrowedMask(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"dir/": 0o755, "file": 0o640})
	h := newHarness(t, aclPolicy(root))
	expect(t, h.run(context.Background(), aclStepWith("data", "")), "succeeded", "ok")
	dir, file := filepath.Join(root, "dir"), filepath.Join(root, "file")
	if _, ok := userPerm(t, dir, backupUID); !ok {
		t.Fatal("fixture: dir has no entry for user 33")
	}
	if _, ok := userPerm(t, file, backupUID); !ok {
		t.Fatal("fixture: file has no entry for user 33")
	}
	if err := os.Chmod(dir, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.Chmod(file, 0o600); err != nil {
		t.Fatal(err)
	}

	expect(t, h.run(context.Background(), revokeStep("data", "")), "succeeded", "ok")
	for path, want := range map[string]os.FileMode{dir: 0o700, file: 0o600} {
		if got := modeOf(t, path); got != want {
			t.Errorf("mode of %s is %o, want %o (revoke widened a narrowed mask)", filepath.Base(path), got, want)
		}
		if hasACL(t, path) {
			t.Errorf("%s still has an access ACL", filepath.Base(path))
		}
	}
}

func TestAclRevokeKeepsForeignEntries(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"file": 0o600})
	file := filepath.Join(root, "file")
	setXattr(t, file, aclXattr, withEntries(6, 0, 0, namedUser(backupUID, 4), namedUser(1000, 6), maskOf(6)))
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), revokeStep("data", ""))
	expect(t, result, "succeeded", "ok")
	if _, ok := userPerm(t, file, backupUID); ok {
		t.Fatal("the entry of user 33 is still there")
	}
	if perm, ok := userPerm(t, file, 1000); !ok || perm != 6 {
		t.Fatalf("user 1000 has %o (%v), want rw-", perm, ok)
	}
	if mode := modeOf(t, file); mode != 0o660 {
		t.Fatalf("mode of file is %o, want 660 (mask rw-)", mode)
	}
	report := onlyReportOf(t, result, "filesystem.acl.revoke")
	if report.Changed != 1 || report.ForeignKept != 1 || report.ModeChanged != 0 || len(report.Paths) != 0 {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclRevokeSkipsHardlinks(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"file": 0o600})
	file := filepath.Join(root, "file")
	setXattr(t, file, aclXattr, withEntries(6, 0, 0, namedUser(backupUID, 4), maskOf(4)))
	if err := os.Link(file, filepath.Join(root, "link")); err != nil {
		t.Fatal(err)
	}
	var before, after unix.Stat_t
	unix.Stat(file, &before)
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), revokeStep("data", ""))
	expect(t, result, "succeeded", "ok")
	unix.Stat(file, &after)
	if before.Ctim != after.Ctim || before.Mode != after.Mode {
		t.Fatal("a hard-linked file was changed")
	}
	if perm, ok := userPerm(t, file, backupUID); !ok || perm != aclPermRead {
		t.Fatal("the entry of a hard-linked file was removed")
	}
	report := onlyReportOf(t, result, "filesystem.acl.revoke")
	if report.Visited != 3 || report.Changed != 0 || report.Skipped != 2 || report.ModeChanged != 0 {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclRevokeDryRunWritesNothing(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"key": 0o600, "shared": 0o600})
	key, shared := filepath.Join(root, "key"), filepath.Join(root, "shared")
	setXattr(t, key, aclXattr, withEntries(6, 0, 0, namedUser(backupUID, 4), maskOf(4)))
	setXattr(t, shared, aclXattr, withEntries(6, 0, 0, namedUser(backupUID, 4), namedUser(1000, 4), maskOf(4)))
	before := map[string][]byte{key: xattrOf(t, key, aclXattr), shared: xattrOf(t, shared, aclXattr)}
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), revokeStep("data", `,"dryRun":true`))
	expect(t, result, "succeeded", "ok")
	for path, raw := range before {
		if !bytes.Equal(xattrOf(t, path, aclXattr), raw) {
			t.Errorf("a dry run changed the ACL of %s", path)
		}
		if mode := modeOf(t, path); mode != 0o640 {
			t.Errorf("a dry run changed the mode of %s to %o", path, mode)
		}
	}
	report := onlyReportOf(t, result, "filesystem.acl.revoke")
	if !report.DryRun || report.Visited != 3 || report.Changed != 2 || report.ModeChanged != 1 || report.ForeignKept != 1 {
		t.Fatalf("unexpected report %+v", report)
	}
	if !reflect.DeepEqual(report.Paths, []string{"key"}) {
		t.Fatalf("paths %q, want [key]", report.Paths)
	}
}

func TestAclRevokeLeavesDefaultAcl(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"dir/": 0o750})
	dir := filepath.Join(root, "dir")
	setXattr(t, dir, aclXattr, withEntries(7, 5, 0, namedUser(backupUID, 5), maskOf(5)))
	setXattr(t, dir, aclDefaultXattr, withEntries(7, 5, 0, namedUser(backupUID, 5), maskOf(5)))
	defaults := xattrOf(t, dir, aclDefaultXattr)
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), revokeStep("data", ""))
	expect(t, result, "succeeded", "ok")
	if hasACL(t, dir) {
		t.Fatal("the access ACL of dir was not removed")
	}
	if mode := modeOf(t, dir); mode != 0o750 {
		t.Fatalf("mode of dir is %o, want 750", mode)
	}
	if !bytes.Equal(xattrOf(t, dir, aclDefaultXattr), defaults) {
		t.Fatal("the default ACL of dir was changed")
	}
	if report := onlyReportOf(t, result, "filesystem.acl.revoke"); report.Changed != 1 || report.ModeChanged != 0 {
		t.Fatalf("unexpected report %+v", report)
	}
}

// TestAclRevokeUndoesAWidenedGrant grants the whole fixture tree with
// widenMode (private objects included) and revokes it again: every object
// is back to its original mode without an ACL, also inside private
// directories (revoke never skips a subtree), and the symlink target and
// the fifo stay untouched.
func TestAclRevokeUndoesAWidenedGrant(t *testing.T) {
	root, outside := tree(t)
	objects := map[string]os.FileMode{".": 0o750, "a.txt": 0o640, "sub": 0o750, "sub/b.bin": 0o750, "sub/deeper": 0o700, "sub/deeper/c.txt": 0o600}
	os.Chmod(filepath.Join(root, "sub", "deeper"), 0o700)
	h := newHarness(t, aclPolicy(root))
	expect(t, h.run(context.Background(), aclStepWith("data", `,"widenMode":true`)), "succeeded", "ok")
	if mode := modeOf(t, filepath.Join(root, "sub", "deeper", "c.txt")); mode != 0o640 {
		t.Fatalf("fixture: c.txt was not widened (%o)", mode)
	}

	result := h.run(context.Background(), revokeStep("data", ""))
	expect(t, result, "succeeded", "ok")
	for relative, mode := range objects {
		path := filepath.Join(root, relative)
		if got := modeOf(t, path); got != mode {
			t.Errorf("mode of %s is %o, want %o", relative, got, mode)
		}
		if hasACL(t, path) {
			t.Errorf("%s still has an access ACL", relative)
		}
	}
	if hasACL(t, filepath.Join(outside, "secret")) || hasACL(t, filepath.Join(root, "fifo")) {
		t.Fatal("the symlink target or the fifo was touched")
	}
	report := onlyReportOf(t, result, "filesystem.acl.revoke")
	if report.Visited != 6 || report.Changed != 6 || report.ModeChanged != 2 {
		t.Fatalf("unexpected report %+v", report)
	}
	if !reflect.DeepEqual(report.Paths, []string{"sub/deeper/", "sub/deeper/c.txt"}) {
		t.Fatalf("paths %q", report.Paths)
	}
}

func TestAclRevokeOnARelativePathTouchesOnlyTheTarget(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"a": 0o600, "b": 0o600})
	for _, name := range []string{"a", "b"} {
		setXattr(t, filepath.Join(root, name), aclXattr, withEntries(6, 0, 0, namedUser(backupUID, 4), maskOf(4)))
	}
	h := newHarness(t, aclPolicy(root))

	result := h.run(context.Background(), revokeStep("data", `,"relativePath":"a"`))
	expect(t, result, "succeeded", "ok")
	if hasACL(t, filepath.Join(root, "a")) || !hasACL(t, filepath.Join(root, "b")) {
		t.Fatal("revoke did not touch exactly the target")
	}
	if report := onlyReportOf(t, result, "filesystem.acl.revoke"); report.Visited != 1 || !reflect.DeepEqual(report.Paths, []string{"a"}) {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclRevokeReportsWhatItCountedWhenTheWalkFails(t *testing.T) {
	root := flatTree(t, map[string]os.FileMode{"a": 0o640, "b/": 0o750, "b/c": 0o640})
	h := newHarness(t, aclPolicy(root, "  tiny:\n    root: "+root+"\n    recursive: true\n    maxEntries: 3\n"))

	result := h.run(context.Background(), revokeStep("tiny", ""))
	expect(t, result, "failed", codeVerification, "walk limit exceeded")
	if report := onlyReportOf(t, result, "filesystem.acl.revoke"); report.Visited != 3 || report.Changed != 0 {
		t.Fatalf("unexpected report %+v", report)
	}
}

func TestAclRevokeRefusesSymlinks(t *testing.T) {
	root, outside := tree(t)
	setXattr(t, filepath.Join(outside, "secret"), aclXattr, withEntries(6, 0, 0, namedUser(backupUID, 4), maskOf(4)))
	h := newHarness(t, aclPolicy(root))

	expect(t, h.run(context.Background(), revokeStep("data", `,"relativePath":"sub/link"`)), "failed", codePolicy, "symlink")
	if !hasACL(t, filepath.Join(outside, "secret")) {
		t.Fatal("a refused target was changed")
	}
}

// TestRevokeUserRecomputesTheMaskLikeSetfacl removes the principal's entry
// and sets the mask to the union of the group class that is left.
func TestRevokeUserRecomputesTheMaskLikeSetfacl(t *testing.T) {
	cases := []struct {
		name      string
		acl       accessACL
		removed   bool
		remaining int
		group     uint16
	}{
		{"no entry", withEntries(6, 4, 0), false, 0, 4},
		{"only the principal", withEntries(6, 0, 0, namedUser(backupUID, 4), maskOf(4)), true, 0, 0},
		{"foreign user", withEntries(6, 0, 0, namedUser(backupUID, 5), namedUser(1000, 6), maskOf(7)), true, 1, 6},
		{"named group and owning group", withEntries(6, 1, 0, namedUser(backupUID, 5), namedGroup(50, 4), maskOf(5)), true, 1, 5},
		{"another user's entry only", withEntries(6, 0, 0, namedUser(1000, 4), maskOf(4)), false, 1, 4},
		{"only the principal, narrowed mask", withEntries(7, 5, 0, namedUser(backupUID, 5), maskOf(0)), true, 0, 0},
		{"owning group above a narrowed mask", withEntries(6, 6, 0, namedUser(backupUID, 4), maskOf(4)), true, 0, 4},
		{"foreign user, narrowed mask", withEntries(6, 4, 0, namedUser(backupUID, 5), namedUser(1000, 6), maskOf(4)), true, 1, 4},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			original := fmt.Sprint(c.acl)
			result, removed, remaining := c.acl.revokeUser(backupUID)
			if removed != c.removed || remaining != c.remaining {
				t.Fatalf("removed=%v remaining=%d, want %v %d", removed, remaining, c.removed, c.remaining)
			}
			if fmt.Sprint(c.acl) != original {
				t.Fatal("revokeUser changed its receiver")
			}
			if got := result.groupClass(); got != c.group {
				t.Fatalf("group class %o, want %o", got, c.group)
			}
			for _, entry := range result {
				if entry.tag == aclUser && entry.id == backupUID {
					t.Fatal("the principal's entry is still there")
				}
				if remaining == 0 && entry.tag == aclMask {
					t.Fatal("a minimal ACL kept its mask")
				}
			}
		})
	}
}
