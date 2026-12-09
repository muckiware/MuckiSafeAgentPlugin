package primitives

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/policy"
)

const controlPolicy = `version: 1
containers:
  nextcloud-app:
    name: nextcloud-app-1
    control:
      stopTimeoutSeconds: 10
      startTimeoutSeconds: 10
  nextcloud-healthy:
    name: nextcloud-app-1
    control:
      stopTimeoutSeconds: 10
      startTimeoutSeconds: 3
      waitHealthy: true
  nextcloud-patient:
    name: nextcloud-app-1
    control:
      stopTimeoutSeconds: 10
      startTimeoutSeconds: 60
      waitHealthy: true
  nextcloud-slow:
    name: nextcloud-app-1
    control:
      stopTimeoutSeconds: 1
      startTimeoutSeconds: 1
  nextcloud-db:
    name: nextcloud-db-1
  other-app:
    name: other-app-1
    control:
      stopTimeoutSeconds: 10
      startTimeoutSeconds: 10
`

const (
	inspectCall = "container inspect --format {{json .State}} nextcloud-app-1"
	stopCall    = "container stop -t 10 nextcloud-app-1"
	startCall   = "container start nextcloud-app-1"
)

func controlStep(alias, operation string) string {
	return `{"primitive":"docker.container.control","containerAlias":"` + alias + `","operation":"` + operation + `"}`
}

func controlHarness(t *testing.T) *harness {
	t.Helper()
	h := newHarness(t, controlPolicy)
	c := h.primitives["docker.container.control"].(*containerControl)
	c.settle, c.poll, c.stopGrace = 10*time.Millisecond, 100*time.Millisecond, time.Second
	return h
}

// fakeDockerControl emulates `docker container inspect|stop|start` of the
// single container s.Container and keeps its state in s.State.
func fakeDockerControl(s fakeScript, args []string) int {
	if raw, err := os.ReadFile(s.State); err == nil {
		_ = json.Unmarshal(raw, &s)
	}
	save := func() {
		raw, _ := json.Marshal(s)
		_ = os.WriteFile(s.State, raw, 0o600)
	}
	if len(args) == 0 || args[len(args)-1] != s.Container {
		fmt.Fprintf(os.Stderr, "Error response from daemon: No such container: %s\n", strings.Join(args, " "))
		return 1
	}
	switch args[0] {
	case "inspect":
		s.CInspects++
		if s.CAutoRestart && s.CState == "exited" && s.CStoppedAtCall > 0 && s.CInspects > s.CStoppedAtCall+1 {
			s.CState = "running"
		}
		save()
		fmt.Println(fakeContainerState(s))
		return 0
	case "stop":
		if s.CStopSleeps {
			time.Sleep(time.Hour)
		}
		if s.CStopExit != 0 {
			return s.CStopExit
		}
		s.CState, s.CStoppedAtCall = "exited", s.CInspects
		save()
		return 0
	case "start":
		if s.CStartExit != 0 {
			return s.CStartExit
		}
		s.CState = "running"
		if s.CStartCrashes {
			s.CState = "exited"
		}
		save()
		return 0
	}
	return 94
}

func fakeContainerState(s fakeScript) string {
	state := map[string]any{
		"Status":     s.CState,
		"Running":    s.CState == "running" || s.CState == "paused" || s.CState == "restarting",
		"Paused":     s.CState == "paused",
		"Restarting": s.CState == "restarting",
		"Pid":        4711,
	}
	if s.CHealth != "" {
		health := s.CHealth
		if s.CHealthyAfter > 0 && s.CInspects >= s.CHealthyAfter {
			health = "healthy"
		}
		state["Health"] = map[string]any{"Status": health, "FailingStreak": 0, "Log": []any{}}
	}
	raw, _ := json.Marshal(state)
	return string(raw)
}

func controlScript(t *testing.T, s fakeScript) *fakeScript {
	t.Helper()
	s.Container = "nextcloud-app-1"
	return script(t, s)
}

func TestContainerStopStopsTheFixedContainerAndChecksItTwice(t *testing.T) {
	h := controlHarness(t)
	s := controlScript(t, fakeScript{CState: "running"})

	expect(t, h.run(context.Background(), controlStep("nextcloud-app", "stop")), "succeeded", "ok")
	want := []string{inspectCall, stopCall, inspectCall, inspectCall}
	if calls := invocations(t, s); !slices.Equal(calls, want) {
		t.Fatalf("invocations %q", calls)
	}
}

func TestContainerStopIsIdempotent(t *testing.T) {
	h := controlHarness(t)
	s := controlScript(t, fakeScript{CState: "exited"})

	expect(t, h.run(context.Background(), controlStep("nextcloud-app", "stop")), "succeeded", "ok")
	if slices.Contains(invocations(t, s), stopCall) {
		t.Fatal("a stopped container was stopped again")
	}
}

func TestContainerStopFailures(t *testing.T) {
	cases := []struct {
		name    string
		script  fakeScript
		summary string
	}{
		{"docker fails", fakeScript{CState: "running", CStopExit: 1}, "docker container stop exited with 1"},
		{"restarted after the stop", fakeScript{CState: "running", CAutoRestart: true}, "running again after the stop"},
		{"restarting", fakeScript{CState: "restarting", CStopExit: 0, CAutoRestart: true}, "restart policy"},
		{"paused", fakeScript{CState: "paused"}, "is paused"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			h := controlHarness(t)
			controlScript(t, c.script)
			expect(t, h.run(context.Background(), controlStep("nextcloud-app", "stop")), "failed", codeContainerStop, c.summary)
		})
	}
}

func TestContainerStopTimesOutWithinItsPolicyBudget(t *testing.T) {
	h := controlHarness(t)
	controlScript(t, fakeScript{CState: "running", CStopSleeps: true})

	started := time.Now()
	expect(t, h.run(context.Background(), controlStep("nextcloud-slow", "stop")), "failed", codeContainerStop, "timed out after 2s")
	if elapsed := time.Since(started); elapsed > 6*time.Second {
		t.Fatalf("took %s", elapsed)
	}
}

func TestContainerStartStartsAStoppedContainer(t *testing.T) {
	h := controlHarness(t)
	s := controlScript(t, fakeScript{CState: "exited"})

	expect(t, h.run(context.Background(), controlStep("nextcloud-app", "start")), "succeeded", "ok")
	if calls := invocations(t, s); !slices.Equal(calls, []string{inspectCall, startCall, inspectCall}) {
		t.Fatalf("invocations %q", calls)
	}

	expect(t, h.run(context.Background(), controlStep("nextcloud-app", "start")), "succeeded", "ok")
	if calls := invocations(t, s); slices.Index(calls[3:], startCall) >= 0 {
		t.Fatalf("a running container was started again: %q", calls)
	}
}

func TestContainerStartFailures(t *testing.T) {
	cases := []struct {
		name    string
		script  fakeScript
		summary string
	}{
		{"docker fails", fakeScript{CState: "exited", CStartExit: 125}, "docker container start exited with 125"},
		{"container exits at once", fakeScript{CState: "exited", CStartCrashes: true}, "expected running"},
		{"paused", fakeScript{CState: "paused"}, "is paused"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			h := controlHarness(t)
			controlScript(t, c.script)
			expect(t, h.run(context.Background(), controlStep("nextcloud-app", "start")), "failed", codeContainerStart, c.summary)
		})
	}
}

func TestContainerRestartStopsThenStarts(t *testing.T) {
	h := controlHarness(t)
	s := controlScript(t, fakeScript{CState: "running"})

	expect(t, h.run(context.Background(), controlStep("nextcloud-app", "restart")), "succeeded", "ok")
	calls := invocations(t, s)
	stop, start := slices.Index(calls, stopCall), slices.Index(calls, startCall)
	if stop < 0 || start < stop {
		t.Fatalf("invocations %q", calls)
	}
}

func TestContainerStartWaitsUntilHealthy(t *testing.T) {
	h := controlHarness(t)
	s := controlScript(t, fakeScript{CState: "exited", CHealth: "starting", CHealthyAfter: 4})

	expect(t, h.run(context.Background(), controlStep("nextcloud-patient", "start")), "succeeded", "ok")
	if calls := invocations(t, s); len(calls) != 5 {
		t.Fatalf("expected 4 inspects around one start, got %q", calls)
	}
}

func TestContainerStartHealthFailures(t *testing.T) {
	cases := []struct {
		name    string
		script  fakeScript
		summary string
	}{
		{"never healthy", fakeScript{CState: "exited", CHealth: "unhealthy"}, "is unhealthy, not healthy within 3s"},
		{"no healthcheck", fakeScript{CState: "exited"}, "has no healthcheck"},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			h := controlHarness(t)
			controlScript(t, c.script)
			expect(t, h.run(context.Background(), controlStep("nextcloud-healthy", "start")), "failed", codeContainerStart, c.summary)
		})
	}
}

func TestContainerControlRequiresAControlBlockAndAKnownContainer(t *testing.T) {
	h := controlHarness(t)
	s := controlScript(t, fakeScript{CState: "running"})

	expect(t, h.run(context.Background(), controlStep("nextcloud-db", "stop")), "failed", codePolicy, "no control block")
	expect(t, h.run(context.Background(), controlStep("missing", "stop")), "failed", codePolicy, `"missing"`)
	if calls := invocations(t, s); len(calls) != 0 {
		t.Fatalf("rejected steps ran %q", calls)
	}
	// other-app-1 is released by the policy but does not exist
	expect(t, h.run(context.Background(), controlStep("other-app", "stop")), "failed", codeContainerStop, "inspect other-app-1 failed with 1")
}

func TestContainerControlPolicyIsStrict(t *testing.T) {
	cases := map[string]string{
		"zero timeout":       "stopTimeoutSeconds: 0\n      startTimeoutSeconds: 10",
		"too long":           "stopTimeoutSeconds: 10\n      startTimeoutSeconds: 1801",
		"missing timeouts":   "waitHealthy: true",
		"unknown field":      "stopTimeoutSeconds: 10\n      startTimeoutSeconds: 10\n      restartPolicy: never",
		"health is not text": "stopTimeoutSeconds: 10\n      startTimeoutSeconds: 10\n      waitHealthy: maybe",
	}
	for name, control := range cases {
		t.Run(name, func(t *testing.T) {
			body := "version: 1\ncontainers:\n  app:\n    name: app-1\n    control:\n      " + control + "\n"
			path := filepath.Join(tempDir(t), "policy.yaml")
			if err := os.WriteFile(path, []byte(body), 0o644); err != nil {
				t.Fatal(err)
			}
			if _, err := policy.NewStore(policy.Sources{File: path}, PolicyDecoders()); err == nil {
				t.Fatal("policy was accepted")
			}
		})
	}
}
