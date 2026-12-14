//go:build linux

package primitives

import (
	"encoding/binary"
	"errors"
	"fmt"
	"sort"

	"golang.org/x/sys/unix"
)

// POSIX access ACL in the kernel's system.posix_acl_access xattr format:
// a little-endian version 2 header followed by {tag u16, perm u16, id u32}.
const (
	aclXattr     = "system.posix_acl_access"
	aclVersion   = 2
	aclUserObj   = 0x01
	aclUser      = 0x02
	aclGroupObj  = 0x04
	aclGroup     = 0x08
	aclMask      = 0x10
	aclOther     = 0x20
	aclUndefined = 0xffffffff
	aclPermRead  = 4
	aclPermExec  = 1
	maxACLBytes  = 4 + 8*1024
)

type aclEntry struct {
	tag  uint16
	perm uint16
	id   uint32
}

type accessACL []aclEntry

// readACL returns the access ACL of fd, or the minimal ACL of its mode.
func readACL(fd int, mode uint32) (accessACL, error) {
	raw := make([]byte, maxACLBytes)
	n, err := unix.Fgetxattr(fd, aclXattr, raw)
	if errors.Is(err, unix.ENODATA) {
		return accessACL{
			{tag: aclUserObj, perm: uint16(mode>>6) & 7, id: aclUndefined},
			{tag: aclGroupObj, perm: uint16(mode>>3) & 7, id: aclUndefined},
			{tag: aclOther, perm: uint16(mode) & 7, id: aclUndefined},
		}, nil
	}
	if err != nil {
		return nil, err
	}
	raw = raw[:n]
	if len(raw) < 4 || (len(raw)-4)%8 != 0 || binary.LittleEndian.Uint32(raw) != aclVersion {
		return nil, errors.New("unsupported access ACL format")
	}
	acl := make(accessACL, 0, (len(raw)-4)/8)
	for offset := 4; offset < len(raw); offset += 8 {
		acl = append(acl, aclEntry{
			tag:  binary.LittleEndian.Uint16(raw[offset:]),
			perm: binary.LittleEndian.Uint16(raw[offset+2:]),
			id:   binary.LittleEndian.Uint32(raw[offset+4:]),
		})
	}
	return acl, nil
}

func (a accessACL) encode() []byte {
	sort.Slice(a, func(i, j int) bool {
		if a[i].tag != a[j].tag {
			return a[i].tag < a[j].tag
		}
		return a[i].id < a[j].id
	})
	raw := binary.LittleEndian.AppendUint32(nil, aclVersion)
	for _, entry := range a {
		raw = binary.LittleEndian.AppendUint16(raw, entry.tag)
		raw = binary.LittleEndian.AppendUint16(raw, entry.perm)
		raw = binary.LittleEndian.AppendUint32(raw, entry.id)
	}
	return raw
}

// grantUser adds perm to the named user entry of uid and makes sure the mask
// lets it through. It never removes a permission and reports whether the
// ACL changed.
func (a accessACL) grantUser(uid uint32, perm uint16) (accessACL, bool) {
	changed := false
	user, mask := -1, -1
	for i, entry := range a {
		switch {
		case entry.tag == aclUser && entry.id == uid:
			user = i
		case entry.tag == aclMask:
			mask = i
		}
	}
	if user < 0 {
		a = append(a, aclEntry{tag: aclUser, id: uid})
		user = len(a) - 1
	}
	if a[user].perm&perm != perm {
		a[user].perm |= perm
		changed = true
	}
	if mask < 0 {
		// a named entry requires a mask: the union of the group class
		var union uint16
		for _, entry := range a {
			if entry.tag == aclUser || entry.tag == aclGroupObj || entry.tag == aclGroup {
				union |= entry.perm
			}
		}
		return append(a, aclEntry{tag: aclMask, perm: union, id: aclUndefined}), true
	}
	if a[mask].perm&perm != perm {
		a[mask].perm |= perm
		changed = true
	}
	return a, changed
}

// canRead reports whether uid with the single group gid (the principal
// keeps no supplementary groups) may read an object owned by st.Uid and
// st.Gid.
func (a accessACL) canRead(st *unix.Stat_t, uid, gid int) bool {
	return a.allows(st, uid, gid, aclPermRead)
}

// allows reports whether uid with the single group gid has every bit of
// perm, following the POSIX ACL access check: owner, named user, owning or
// named group, other; named entries and groups are limited by the mask.
func (a accessACL) allows(st *unix.Stat_t, uid, gid int, perm uint16) bool {
	mask, groupMatched, groupAllows := uint16(7), false, false
	var user, other *aclEntry
	for i := range a {
		switch a[i].tag {
		case aclMask:
			mask = a[i].perm
		case aclUser:
			if a[i].id == uint32(uid) {
				user = &a[i]
			}
		case aclOther:
			other = &a[i]
		}
	}
	if st.Uid == uint32(uid) {
		return a.ownerPerm()&perm == perm
	}
	if user != nil {
		return user.perm&mask&perm == perm
	}
	for _, entry := range a {
		owningGroup := entry.tag == aclGroupObj && st.Gid == uint32(gid)
		if owningGroup || (entry.tag == aclGroup && entry.id == uint32(gid)) {
			groupMatched = true
			groupAllows = groupAllows || entry.perm&mask&perm == perm
		}
	}
	if groupMatched {
		return groupAllows
	}
	return other != nil && other.perm&perm == perm
}

// groupClass is the permission the group bits of the visible mode show:
// the mask when there is one, otherwise the owning group entry.
func (a accessACL) groupClass() uint16 {
	group := uint16(0)
	for _, entry := range a {
		switch entry.tag {
		case aclMask:
			return entry.perm
		case aclGroupObj:
			group = entry.perm
		}
	}
	return group
}

func (a accessACL) ownerPerm() uint16 {
	for _, entry := range a {
		if entry.tag == aclUserObj {
			return entry.perm
		}
	}
	return 0
}

// grantOutcome is what grantRead did (or, in a dry run, would do).
type grantOutcome int

const (
	// grantUnchanged: the ACL already grants the access, or the principal
	// can already read the object; nothing is written.
	grantUnchanged grantOutcome = iota
	// grantChanged: the ACL was (or would be) written; the visible mode
	// stays the same.
	grantChanged
	// grantSkipped: the grant would change the visible mode and widen was
	// not allowed; nothing is written.
	grantSkipped
	// grantWidened: like grantChanged, but the visible mode changed (only
	// with widen).
	grantWidened
)

// grantRead gives the principal read access to the object of fd: read for
// regular files (also executable ones), read and search for directories. A grant
// that would change the visible mode (the group bits show the mask) is
// skipped unless widen allows it; an object the principal can already
// access then stays unchanged. A dry run decides the same but never
// writes. The ACL of a hard-linked file is never changed: it would also
// apply to the file's other names, which may lie outside the root. Such a
// file is accepted unchanged when the principal can already read it.
func grantRead(fd int, st *unix.Stat_t, principal principalEntry, widen, dryRun bool) (grantOutcome, error) {
	kind := st.Mode & unix.S_IFMT
	acl, err := readACL(fd, st.Mode)
	if err != nil {
		return grantUnchanged, fmt.Errorf("read ACL: %w", err)
	}
	if kind == unix.S_IFREG && st.Nlink != 1 {
		if acl.canRead(st, principal.UID, principal.GID) {
			return grantUnchanged, nil
		}
		return grantUnchanged, errors.New("refusing to change the ACL of a hard-linked file the principal cannot read")
	}
	// a backup only reads files; directories also need search
	perm := uint16(aclPermRead)
	if kind == unix.S_IFDIR {
		perm |= aclPermExec
	}
	// grantUser changes entries in place; acl must stay the current state
	granted, changed := append(accessACL(nil), acl...).grantUser(uint32(principal.UID), perm)
	if !changed {
		return grantUnchanged, nil
	}
	outcome := grantChanged
	if uint32(granted.groupClass())<<3 != st.Mode&0o070 {
		if !widen {
			if acl.allows(st, principal.UID, principal.GID, perm) {
				return grantUnchanged, nil
			}
			return grantSkipped, nil
		}
		outcome = grantWidened
	}
	if dryRun {
		return outcome, nil
	}
	if err := unix.Fsetxattr(fd, aclXattr, granted.encode(), 0); err != nil {
		return grantUnchanged, fmt.Errorf("write ACL: %w", err)
	}
	return outcome, nil
}

// revokeUser removes the named user entry of uid from a copy of the ACL.
// When other named entries remain, the mask becomes the union of the group
// class (the owning group and every named entry), like `setfacl -x`;
// otherwise the result is the minimal ACL without a mask, whose group
// class is the owning group entry. Both are limited by the old mask, so a
// revoke never widens: a mask narrowed by hand (chmod) stays narrowed.
func (a accessACL) revokeUser(uid uint32) (result accessACL, removed bool, remainingNamed int) {
	union, limit := uint16(0), uint16(7)
	for _, entry := range a {
		switch {
		case entry.tag == aclUser && entry.id == uid:
			removed = true
		case entry.tag == aclMask:
			limit = entry.perm // recomputed below
		default:
			if entry.tag == aclUser || entry.tag == aclGroup {
				remainingNamed++
			}
			if entry.tag == aclUser || entry.tag == aclGroup || entry.tag == aclGroupObj {
				union |= entry.perm
			}
			result = append(result, entry)
		}
	}
	if !removed {
		return append(accessACL(nil), a...), false, remainingNamed
	}
	if remainingNamed == 0 {
		return result.limitGroupObj(limit), true, 0
	}
	return append(result, aclEntry{tag: aclMask, perm: union & limit, id: aclUndefined}), true, remainingNamed
}

// limitGroupObj limits the owning group entry to limit (in place).
func (a accessACL) limitGroupObj(limit uint16) accessACL {
	for i := range a {
		if a[i].tag == aclGroupObj {
			a[i].perm &= limit
		}
	}
	return a
}

// revokeOutcome is what revokeRead did (or, in a dry run, would do).
type revokeOutcome struct {
	// changed: the principal's entry was (or would be) removed.
	changed bool
	// modeChanged: the group bits of the visible mode changed with it.
	modeChanged bool
	// foreignKept: other named entries stay, the ACL is rewritten.
	foreignKept bool
	// skipped: a hard-linked file carries the entry and stays unchanged.
	skipped bool
}

// revokeRead removes the principal's named entry from the access ACL of
// fd. Without other named entries the access ACL is removed and the group
// bits fall back to the owning group entry AND the old mask; otherwise the
// mask is recomputed and limited by the old mask. A revoke never widens. Default ACLs stay untouched. The ACL of a hard-linked file is
// never changed: it would also apply to the file's other names, which may
// lie outside the root. A dry run decides the same but never writes.
func revokeRead(fd int, st *unix.Stat_t, uid uint32, dryRun bool) (revokeOutcome, error) {
	acl, err := readACL(fd, st.Mode)
	if err != nil {
		return revokeOutcome{}, fmt.Errorf("read ACL: %w", err)
	}
	revoked, removed, remaining := acl.revokeUser(uid)
	if !removed {
		return revokeOutcome{}, nil
	}
	if st.Mode&unix.S_IFMT == unix.S_IFREG && st.Nlink != 1 {
		return revokeOutcome{skipped: true}, nil
	}
	group := uint32(revoked.groupClass()) << 3
	outcome := revokeOutcome{changed: true, modeChanged: group != st.Mode&0o070, foreignKept: remaining > 0}
	if dryRun {
		return outcome, nil
	}
	if remaining > 0 {
		if err := unix.Fsetxattr(fd, aclXattr, revoked.encode(), 0); err != nil {
			return revokeOutcome{}, fmt.Errorf("write ACL: %w", err)
		}
		return outcome, nil
	}
	return outcome, removeACL(fd, st.Mode, group)
}

// removeACL removes the access ACL of fd and shows group as the group bits.
// Removing the xattr keeps the mode (the group bits still show the old
// mask), so the mode is set first: group is the owning group AND the old
// mask, so with the ACL still present that only narrows the mask, and a
// failure in between never widens access.
func removeACL(fd int, mode, group uint32) error {
	if err := unix.Fchmod(fd, mode&0o7707|group); err != nil {
		return fmt.Errorf("restore mode: %w", err)
	}
	if err := unix.Fremovexattr(fd, aclXattr); err != nil {
		return fmt.Errorf("remove ACL: %w", err)
	}
	return nil
}
