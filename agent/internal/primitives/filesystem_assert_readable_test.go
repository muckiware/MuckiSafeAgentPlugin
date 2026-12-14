//go:build linux

package primitives

import (
	"context"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
	"time"

	"golang.org/x/sys/unix"

	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/agent"
	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/executor"
)

func checkPolicy(root string) string {
	return aclPolicy(root, "  tiny:\n    root: "+root+"\n    recursive: true\n    maxEntries: 3\n") + `checks:
  files:
    pathAlias: data
    readableBy: backup
    relativePaths: [., a.txt, sub/deeper]
  tree:
    pathAlias: data
    readableBy: backup
    recursive: true
  tiny-tree:
    pathAlias: tiny
    readableBy: backup
    recursive: true
  through-link:
    pathAlias: data
    readableBy: backup
    relativePaths: [sub/link]
  current-bak:
    pathAlias: data
    readableBy: backup
    match: {directory: sub, suffix: .BAK, createdByCurrentRun: true, minimumSize: 1}
  two-keys:
    pathAlias: data
    readableBy: backup
    match: {directory: ., suffix: .xml, minimumCount: 2}
  orphan:
    pathAlias: data
    readableBy: nobody
    recursive: true
`
}

func assertStep(check string) string {
	return `{"primitive":"filesystem.assert-readable","checkAlias":"` + check + `"}`
}

// runDirect runs a primitive outside the executor with a chosen run start.
func runDirect(t *testing.T, h *harness, name, check string, started time.Time) error {
	t.Helper()
	return h.primitives[name].Run(context.Background(), executor.StepContext{
		Job: agent.Job{ID: testJobID}, Step: map[string]any{"primitive": name, "checkAlias": check},
		Started: started, Policy: h.store().Current(), Gate: func() error { return nil },
	})
}

func code(err error) string {
	if stepError, ok := err.(*executor.StepError); ok {
		return stepError.Code
	}
	return ""
}

func TestAssertReadableChecksAsThePrincipalNotAsRoot(t *testing.T) {
	root, _ := tree(t)
	h := newHarness(t, checkPolicy(root))

	expect(t, h.run(context.Background(), assertStep("files")), "failed", codeVerification, "permission denied")
	// the tree holds the private sub/deeper/c.txt (0600), which acl.read
	// only grants with widenMode
	expect(t, h.run(context.Background(), aclStepWith("data", `,"widenMode":true`), assertStep("files"), assertStep("tree")), "succeeded", "ok")
}

func TestAssertReadableRecursiveFindsAnUnreadableDescendant(t *testing.T) {
	root, _ := tree(t)
	h := newHarness(t, checkPolicy(root))
	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
	if err := unix.Removexattr(filepath.Join(root, "sub", "deeper", "c.txt"), aclXattr); err != nil {
		t.Fatal(err)
	}

	expect(t, h.run(context.Background(), assertStep("files")), "succeeded", "ok")
	expect(t, h.run(context.Background(), assertStep("tree")), "failed", codeVerification, "sub/deeper/c.txt", "permission denied")
	expect(t, h.run(context.Background(), assertStep("tiny-tree")), "failed", codeVerification, "walk limit exceeded")
}

func TestAssertReadableRequiresSearchOnListedDirectories(t *testing.T) {
	root, _ := tree(t)
	h := newHarness(t, checkPolicy(root))
	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
	deeper := filepath.Join(root, "sub", "deeper")
	fd, _ := unix.Open(deeper, unix.O_RDONLY|unix.O_DIRECTORY, 0)
	readOnly := accessACL{{tag: aclUserObj, perm: 7, id: aclUndefined}, {tag: aclUser, perm: 4, id: backupUID},
		{tag: aclGroupObj, perm: 5, id: aclUndefined}, {tag: aclMask, perm: 5, id: aclUndefined}, {tag: aclOther, perm: 0, id: aclUndefined}}
	if err := unix.Fsetxattr(fd, aclXattr, readOnly.encode(), 0); err != nil {
		t.Fatal(err)
	}
	unix.Close(fd)

	expect(t, h.run(context.Background(), assertStep("files")), "failed", codeVerification, "sub/deeper: search")
}

func TestAssertReadableRefusesLinksAndUnknownAliases(t *testing.T) {
	root, _ := tree(t)
	h := newHarness(t, checkPolicy(root))
	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")

	expect(t, h.run(context.Background(), assertStep("through-link")), "failed", codePolicy, "symlink")
	expect(t, h.run(context.Background(), assertStep("unknown")), "failed", codePolicy, "unknown")
	expect(t, h.run(context.Background(), assertStep("orphan")), "failed", codePolicy, "nobody")
}

func TestAssertReadableMatchRequiresACurrentNonEmptyReadableFile(t *testing.T) {
	root, _ := tree(t)
	h := newHarness(t, checkPolicy(root))
	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
	sub := filepath.Join(root, "sub")
	write := func(name, content string, mode os.FileMode) {
		t.Helper()
		if err := os.WriteFile(filepath.Join(sub, name), []byte(content), mode); err != nil {
			t.Fatal(err)
		}
		os.Chmod(filepath.Join(sub, name), mode)
	}
	write("stale.BAK", "old", 0o644)
	write("empty.BAK", "", 0o644)
	os.Symlink(filepath.Join(sub, "stale.BAK"), filepath.Join(sub, "link.BAK"))
	afterStale := time.Now().Add(2 * time.Second)

	err := runDirect(t, h, "filesystem.assert-readable", "current-bak", afterStale)
	if code(err) != codeVerification {
		t.Fatalf("a stale or empty .BAK must not satisfy the check: %v", err)
	}
	if err := runDirect(t, h, "filesystem.assert-readable", "current-bak", time.Now().Add(-2*time.Second)); err != nil {
		t.Fatalf("a current non-empty .BAK must satisfy the check: %v", err)
	}

	write("private.BAK", "new", 0o600)
	if err := runDirect(t, h, "filesystem.assert-readable", "current-bak", time.Now().Add(-2*time.Second)); code(err) != codeVerification {
		t.Fatalf("a matching unreadable file must fail the check: %v", err)
	}
}

func TestAssertReadableMatchCountsFiles(t *testing.T) {
	root, _ := tree(t)
	h := newHarness(t, checkPolicy(root))
	for _, name := range []string{"key-1.xml", "notes.txt"} {
		os.WriteFile(filepath.Join(root, name), []byte("<key/>"), 0o644)
	}
	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
	expect(t, h.run(context.Background(), assertStep("two-keys")), "failed", codeVerification, "1 of at least 2")

	os.WriteFile(filepath.Join(root, "key-2.xml"), []byte("<key/>"), 0o644)
	expect(t, h.run(context.Background(), assertStep("two-keys")), "succeeded", "ok")
}

func TestAssertReadableNeverEscapesThroughAConcurrentSymlinkSwap(t *testing.T) {
	root, outside := tree(t)
	h := newHarness(t, checkPolicy(root))
	expect(t, h.run(context.Background(), aclStep("data")), "succeeded", "ok")
	// the outside is readable for everybody: an escape would succeed
	os.Chmod(outside, 0o755)
	os.Chmod(filepath.Join(outside, "secret"), 0o644)
	os.Remove(filepath.Join(root, "sub", "link"))
	os.WriteFile(filepath.Join(outside, "x.BAK"), []byte("outside"), 0o644)

	stop := swapper(t, filepath.Join(root, "sub"), outside)
	defer stop()
	for i := 0; i < 100; i++ {
		// sub holds no .BAK; only an escape to the outside could match
		if err := runDirect(t, h, "filesystem.assert-readable", "current-bak", time.Now().Add(-time.Hour)); err == nil {
			t.Fatal("the check escaped through a swapped symlink")
		}
	}
}

// privateTree builds a root-owned tree only root can read:
//
//	root/            0700
//	  private/       0700
//	    secret       0600
func privateTree(t *testing.T) string {
	t.Helper()
	root := filepath.Join(tempDir(t), "private-root")
	private := filepath.Join(root, "private")
	for _, dir := range []string{root, private} {
		if err := os.Mkdir(dir, 0o700); err != nil {
			t.Fatal(err)
		}
		os.Chmod(dir, 0o700)
	}
	secret := filepath.Join(private, "secret")
	if err := os.WriteFile(secret, []byte("secret"), 0o600); err != nil {
		t.Fatal(err)
	}
	os.Chmod(secret, 0o600)
	for _, path := range []string{root, private, secret} {
		if err := os.Lchown(path, 0, 0); err != nil {
			t.Fatal(err)
		}
	}
	return root
}

func capabilityPolicy(root string) string {
	return "version: 1\npaths:\n  private:\n    root: " + root + "\n    recursive: true\n" +
		"principals:\n  backup:\n    uid: 33\n    gid: 33\n" + `checks:
  plain:
    pathAlias: private
    readableBy: backup
    recursive: true
    relativePaths: [., private, private/secret]
  capable:
    pathAlias: private
    readableBy: backup
    readCapability: dacReadSearch
    recursive: true
    relativePaths: [., private, private/secret]
`
}

// requireReadSearch skips where the test process itself lacks
// CAP_DAC_READ_SEARCH (a default Docker container); the agent's unit and
// CI's root runner have it.
func requireReadSearch(t *testing.T) {
	t.Helper()
	header := unix.CapUserHeader{Version: unix.LINUX_CAPABILITY_VERSION_3}
	var data [2]unix.CapUserData
	if err := unix.Capget(&header, &data[0]); err != nil {
		t.Fatal(err)
	}
	if data[0].Permitted&(1<<unix.CAP_DAC_READ_SEARCH) == 0 {
		t.Skip("the test process lacks CAP_DAC_READ_SEARCH (docker run --cap-add=DAC_READ_SEARCH)")
	}
}

func TestAssertReadableWithCapabilityReadsPrivateTree(t *testing.T) {
	requireReadSearch(t)
	root := privateTree(t)
	h := newHarness(t, capabilityPolicy(root))

	expect(t, h.run(context.Background(), assertStep("plain")), "failed", codeVerification, "permission denied")
	expect(t, h.run(context.Background(), assertStep("capable")), "succeeded", "ok")
}

func TestAssertReadableWithoutCapabilityStillFails(t *testing.T) {
	root := privateTree(t)
	h := newHarness(t, capabilityPolicy(root))

	expect(t, h.run(context.Background(), assertStep("plain")), "failed", codeVerification, "permission denied")
}

// TestAsPrincipalRaisesOnlyReadSearchOnTheLockedThread inspects the
// effective set the principal's thread sees.
func TestAsPrincipalRaisesOnlyReadSearchOnTheLockedThread(t *testing.T) {
	requireReadSearch(t)
	effective := func(readSearch bool) [2]uint32 {
		t.Helper()
		var got [2]uint32
		err := asPrincipal(principalEntry{UID: backupUID, GID: backupUID}, readSearch, func() error {
			header := unix.CapUserHeader{Version: unix.LINUX_CAPABILITY_VERSION_3}
			var data [2]unix.CapUserData
			err := unix.Capget(&header, &data[0])
			got = [2]uint32{data[0].Effective, data[1].Effective}
			return err
		})
		if err != nil {
			t.Fatal(err)
		}
		return got
	}
	if got := effective(true); got != [2]uint32{1 << unix.CAP_DAC_READ_SEARCH, 0} {
		t.Fatalf("effective set %#x, want only CAP_DAC_READ_SEARCH", got)
	}
	if got := effective(false); got[0]&(1<<unix.CAP_DAC_READ_SEARCH) != 0 {
		t.Fatalf("effective set %#x holds CAP_DAC_READ_SEARCH without the key", got)
	}
	// the capability never leaks to the test's own thread
	header := unix.CapUserHeader{Version: unix.LINUX_CAPABILITY_VERSION_3}
	var data [2]unix.CapUserData
	runtime.LockOSThread()
	defer runtime.UnlockOSThread()
	if err := unix.Capget(&header, &data[0]); err != nil || data[0].Effective&(1<<unix.CAP_DAC_OVERRIDE) == 0 {
		t.Fatalf("the caller's thread lost its capabilities: %#x, %v", data[0].Effective, err)
	}
}

// TestAsPrincipalFailsWhenReadSearchCannotBeRaised drops the capability
// from the permitted set of a throwaway thread first: the switch must fail
// instead of checking without it.
func TestAsPrincipalFailsWhenReadSearchCannotBeRaised(t *testing.T) {
	result := make(chan error, 1)
	go func() {
		runtime.LockOSThread() // never unlocked: the thread is discarded
		header := unix.CapUserHeader{Version: unix.LINUX_CAPABILITY_VERSION_3}
		var data [2]unix.CapUserData
		if err := unix.Capget(&header, &data[0]); err != nil {
			result <- err
			return
		}
		data[0].Permitted &^= 1 << unix.CAP_DAC_READ_SEARCH
		data[0].Effective &^= 1 << unix.CAP_DAC_READ_SEARCH
		data[0].Inheritable &^= 1 << unix.CAP_DAC_READ_SEARCH
		if err := unix.Capset(&header, &data[0]); err != nil {
			result <- err
			return
		}
		result <- enterPrincipal(principalEntry{UID: backupUID, GID: backupUID}, true)
	}()
	err := <-result
	if err == nil || !strings.Contains(err.Error(), "CAP_DAC_READ_SEARCH") {
		t.Fatalf("raising a missing capability must fail: %v", err)
	}
}
