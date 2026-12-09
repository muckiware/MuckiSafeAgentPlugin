package primitives

import (
	"context"
	"encoding/json"
	"fmt"
	"strconv"
	"time"

	"github.com/muckiware/MuckiSafeAgentPlugin/agent/internal/executor"
)

const (
	// containerInspectTimeout bounds one `docker container inspect`.
	containerInspectTimeout = 30 * time.Second
	// containerInspectLimit bounds the State JSON (health logs included).
	containerInspectLimit = 64 * 1024
)

// containerControl stops, starts or restarts the exact container of a
// container alias through `/usr/bin/docker container` and verifies its state
// afterwards. Only containers whose policy entry has a control block may be
// controlled; timeouts and the health condition come from that block.
type containerControl struct {
	docker string
	// stopGrace is the time docker gets on top of the stop timeout to kill
	// the container and report back.
	stopGrace time.Duration
	// settle is the delay before the second state check after a stop, which
	// catches a restart policy or orchestrator starting the container again.
	settle time.Duration
	// poll is the interval of the health check after a start.
	poll time.Duration
}

// containerState is the part of `docker container inspect` .State the
// primitive relies on.
type containerState struct {
	Status     string
	Running    bool
	Paused     bool
	Restarting bool
	Health     *struct{ Status string }
}

// controlTarget is a resolved container alias with its control block.
type controlTarget struct {
	alias   string
	name    string
	control containerControlEntry
}

func (c *containerControl) Run(ctx context.Context, step executor.StepContext) error {
	entry, alias, err := resolve[containerEntry](step, "containerAlias", sectionContainers)
	if err != nil {
		return err
	}
	if entry.Control == nil {
		return failure(codePolicy, "container %s has no control block in the local policy section %s", alias, sectionContainers)
	}
	target := controlTarget{alias: alias, name: entry.Name, control: *entry.Control}
	operation, _ := step.Step["operation"].(string)
	if operation != "start" {
		if err := c.stop(ctx, step, target); err != nil {
			return err
		}
	}
	if operation == "stop" {
		return nil
	}
	return c.start(ctx, step, target)
}

// stop stops a running container and verifies it stays stopped. An already
// stopped container is verified the same way.
func (c *containerControl) stop(ctx context.Context, step executor.StepContext, t controlTarget) error {
	before, err := c.inspect(ctx, step, t, codeContainerStop)
	if err != nil {
		return err
	}
	if before.Paused {
		return failure(codeContainerStop, "container %s (%s) is paused", t.alias, t.name)
	}
	if before.Running || before.Restarting {
		timeout := time.Duration(t.control.StopTimeoutSeconds)*time.Second + c.stopGrace
		args := []string{"container", "stop", "-t", strconv.Itoa(t.control.StopTimeoutSeconds), t.name}
		if err := c.runDocker(ctx, step, args, timeout, codeContainerStop); err != nil {
			return err
		}
	}
	if err := c.expectStopped(ctx, step, t, "after the stop"); err != nil {
		return err
	}
	if err := wait(ctx, c.settle); err != nil {
		return err
	}
	return c.expectStopped(ctx, step, t, "again after the stop (restart policy or orchestrator)")
}

func (c *containerControl) expectStopped(ctx context.Context, step executor.StepContext, t controlTarget, when string) error {
	state, err := c.inspect(ctx, step, t, codeContainerStop)
	if err != nil {
		return err
	}
	if state.Running || state.Restarting || (state.Status != "exited" && state.Status != "created") {
		return failure(codeContainerStop, "container %s (%s) is %s %s, expected exited", t.alias, t.name, state.Status, when)
	}
	return nil
}

// start starts a stopped container and verifies it runs, healthy if the
// policy requires it, within the start timeout.
func (c *containerControl) start(ctx context.Context, step executor.StepContext, t controlTarget) error {
	timeout := time.Duration(t.control.StartTimeoutSeconds) * time.Second
	deadline := time.Now().Add(timeout)
	before, err := c.inspect(ctx, step, t, codeContainerStart)
	if err != nil {
		return err
	}
	if before.Paused {
		return failure(codeContainerStart, "container %s (%s) is paused", t.alias, t.name)
	}
	if !before.Running {
		if err := c.runDocker(ctx, step, []string{"container", "start", t.name}, timeout, codeContainerStart); err != nil {
			return err
		}
	}
	after, err := c.inspect(ctx, step, t, codeContainerStart)
	if err != nil {
		return err
	}
	if !after.Running || after.Restarting || after.Paused {
		return failure(codeContainerStart, "container %s (%s) is %s after the start, expected running", t.alias, t.name, after.Status)
	}
	if !t.control.WaitHealthy {
		return nil
	}
	return c.waitHealthy(ctx, step, t, after, deadline)
}

// waitHealthy polls the docker health status until it is healthy or the
// start deadline passes. A container without a healthcheck fails at once.
func (c *containerControl) waitHealthy(ctx context.Context, step executor.StepContext, t controlTarget, state containerState, deadline time.Time) error {
	for {
		if state.Health == nil {
			return failure(codeContainerStart, "container %s (%s) has no healthcheck, but the local policy requires waitHealthy", t.alias, t.name)
		}
		if state.Health.Status == "healthy" {
			return nil
		}
		if !state.Running {
			return failure(codeContainerStart, "container %s (%s) stopped while waiting for it to become healthy", t.alias, t.name)
		}
		if time.Now().Add(c.poll).After(deadline) {
			return failure(codeContainerStart, "container %s (%s) is %s, not healthy within %ds", t.alias, t.name, state.Health.Status, t.control.StartTimeoutSeconds)
		}
		if err := wait(ctx, c.poll); err != nil {
			return err
		}
		if err := step.Gate(); err != nil {
			return fmt.Errorf("no new health check may start: %w", err)
		}
		next, err := c.inspect(ctx, step, t, codeContainerStart)
		if err != nil {
			return err
		}
		state = next
	}
}

// inspect reads the container state; its output never enters the job tails.
func (c *containerControl) inspect(ctx context.Context, step executor.StepContext, t controlTarget, code string) (containerState, error) {
	output := &limitedBuffer{limit: containerInspectLimit}
	status, err := runBounded(ctx, step, executor.Command{
		Path:   c.docker,
		Args:   []string{"container", "inspect", "--format", "{{json .State}}", t.name},
		Stdout: output,
	}, containerInspectTimeout, code)
	if err != nil {
		return containerState{}, err
	}
	if status.ExitCode != 0 || output.overflow {
		return containerState{}, failure(code, "docker container inspect %s failed with %d", t.name, status.ExitCode)
	}
	var state containerState
	if err := json.Unmarshal(output.Bytes(), &state); err != nil || state.Status == "" {
		return containerState{}, failure(code, "docker container inspect %s returned no container state", t.name)
	}
	return state, nil
}

// runDocker runs one state-changing docker command. The container name comes
// from the policy and cannot start with "-", so it is never parsed as an
// option.
func (c *containerControl) runDocker(ctx context.Context, step executor.StepContext, args []string, timeout time.Duration, code string) error {
	status, err := runBounded(ctx, step, executor.Command{Path: c.docker, Args: args}, timeout, code)
	if err != nil {
		return err
	}
	if status.ExitCode != 0 {
		return failure(code, "docker %s %s exited with %d", args[0], args[1], status.ExitCode)
	}
	return nil
}

// wait sleeps for d unless the execution is stopped first.
func wait(ctx context.Context, d time.Duration) error {
	timer := time.NewTimer(d)
	defer timer.Stop()
	select {
	case <-timer.C:
		return nil
	case <-ctx.Done():
		return fmt.Errorf("%w: %v", executor.ErrStopped, context.Cause(ctx))
	}
}
