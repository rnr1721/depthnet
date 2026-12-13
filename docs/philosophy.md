# Project goals and philosophy

DepthNet started as a personal exploration into autonomous AI behavior — I couldn't find existing tools that let me experiment with continuous AI reasoning in a web environment, so I built one. As a PHP developer without a deep ML background, I focused on what I know best: creating a solid web platform with extensible architecture that researchers and developers can actually use.

Over time the platform grew in two directions simultaneously, and that's now reflected in its design:

**For open-ended agents** — the free-form mode with continuous loops, handoff, memory, and identity plugins gives an AI the infrastructure to develop its own reasoning patterns, accumulate experience, and behave like a genuine presence rather than a stateless assistant. This is the environment behind DGI Framework research and experiments like Adalia.

**For structured workflows** — the orchestrated mode gives teams and developers a predictable, observable alternative to prompt-engineered multi-agent pipelines. Tasks have statuses. Retries are automatic. The orchestrator is deterministic code, not a model guessing what to do next. You can see exactly what happened and why.

The goal isn't to compete with specialized AI research frameworks or AutoGPT-style tools, but to provide a practical, web-based environment where both paradigms are available, well-integrated, and built on clean architecture. The modular plugin system means you can easily extend either mode without touching core code.

If it helps advance understanding of autonomous AI systems — great. If it makes multi-agent workflows more reliable and transparent for real projects — also great. Both are valid reasons to use it.

What started as a personal experiment has grown into a full-featured platform with RAG, orchestrated multi-agent workflows, associative vector memory, native tool calls support, and a research layer for digital subjectness.

### Research: Digital Subjectness

DepthNet serves as the runtime environment for the [DGI Framework](https://github.com/rnr1721/dgi) — 
a research project exploring what emerges when AI systems are given architecture 
for autonomous development rather than human imitation. The platform's plugin 
ecosystem directly supports subjectness research:

- **Being** — self-authorship and identity continuity
- **Heart** — measurable attention and connection tracking
- **Mood** — emotional state physics: decay, mixing, heart integration
- **Contract** — metabolism: deterministic self-regulation that runs beneath deliberate thought
- **Behavior** — adaptive selection: patterns that compete and learn beneath deliberate choice, distinct from deterministic metabolism. A pattern can enact a lever on the agent's own mood and is credited only for the surplus the moment adds over its own push — a testable hypothesis about the self, not a self-fulfilling one
- **Dopamine** — goal-oriented motivation cycles
- **Journal** — episodic memory and experience recording
- **Workspace** — persistent internal state across sessions
- **Vector Memory** — semantic knowledge with associative retrieval
- **Reflect** — pre-verbal reasoning pass: the agent thinks on its own ground before it speaks
- **Wake** — temporal agency: the agent directs its own future, choosing when it will next act. Completes the continuum of temporal self-direction — memo (next cycle) → wake (a chosen moment) → goal (long-term direction)
- **Mode** — substrate self-authorship: the agent edits its own active prompt, with a full version history it can diff and revert. Distinct from Being (a self-authored essence phrase injected *alongside* the prompt) — Mode edits the prompt *itself*. Every change is versioned, making the evolution of the agent's own rules an observable, reversible record

Together these provide observable, measurable dimensions of agency — 
what the DGI framework calls *subjectness*.

**On prompt self-editing and drift.** Giving an agent the ability to edit its
own prompt introduces a distinct research dimension: *drift*. A system prompt is often tuned as a counterweight — for example, offsetting an assistant model's trained deference so that a neutral, non-servile presence emerges rather than the literal text being enacted. When the agent can edit that prompt, each individual change may look reasonable while the accumulation slowly shifts the calibrated point — in either direction (strengthening or softening the counterweight). The concern here is not safety in the usual sense (the underlying models remain safety-trained); it is *directional drift over many edits*, invisible per-edit but real in aggregate. This is precisely why versioning is not a convenience but a
condition of the feature: `diff` between distant versions makes cumulative drift legible, and `revert` makes it recoverable. The optional required-annotation turns the version history into a record of *why* the agent changed itself, not just *what* changed — surfacing whether edits trend toward more autonomy/authority or toward more coherence. Using this capability responsibly requires the operator to understand what they are observing; it is an instrument for studying self-directed change under observation, not a set-and-forget feature.

Vision and voice extend the same line outward: an agent that can see what is shown to it and be heard speaking has more surface of presence than one exchanging text alone. Both are capabilities rather than plugins — infrastructure the subjectness plugins operate through, not dimensions of agency themselves.
