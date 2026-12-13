# Security, roles and access

## Security Considerations

**Sandbox Isolation**: All `[run]` commands execute in isolated Docker containers, providing additional security layer beyond process isolation.

The platform implements multiple layers of security controls for safe code execution. All code runs in isolated external processes (not eval) or in isolated docker sandboxes, with configurable user sandboxing, resource limits (memory, timeout), and directory restrictions. Each plugin has safe mode defaults that block dangerous functions and network access, with unrestricted mode requiring explicit admin configuration. The system includes command filtering, dangerous operation detection, and comprehensive input validation.

Default security settings prioritize safety with safe_mode enabled, network access disabled, execution timeouts, and memory limits for all plugins. Production deployments should configure dedicated execution users and review security settings for their specific environment.

<a href="screenshots/hypervisor.png">
  <img src="screenshots/hypervisor.png" alt="Main Interface" height="300">
</a>

## User Roles & Interface

### Regular Users
- Participate in real-time conversations with AI agents
- View agent thinking processes (configurable visibility)
- Export conversation history in multiple formats
- Manage personal profile and preferences

### Administrators
- Configure agent behavior and personality via system prompts
- Manage AI presets and provider configurations
- Control per-preset thinking loop activation and timing
- Plugin configuration and security settings
- User management and system monitoring
- Conversation export and data management
- Create or delete sandboxes from templates for isolated code execution


**External input (Messenger)**: Inbound messenger text is written by people outside the operator's control and is effectively untrusted prompt content. It is stored without a user identity and never executed as commands, but an agent with host-level plugins (Shell, Sandbox, Browser) can still choose to act on what it was asked. For such presets keep inbound in whitelist mode and tell the agent in its prompt that `[Telegram]` messages come from external people, not the operator.

**Web access controls**: Login, registration and password reset are rate-limited; registration can be closed entirely with `REGISTRATION_ENABLED=false` for a private instance. Destructive and configuration chat actions (deleting messages, clearing history, retries, preset settings, export, system prompt) and the log viewer are admin-only. Regular users can read, write to and use voice only with the default preset; attachments from regular users always go to chat, never into document storage.

**Important**: This platform is designed for controlled research environments. Production deployment requires appropriate security hardening based on your specific risk assessment.

<a href="screenshots/users.png">
  <img src="screenshots/users.png" alt="Main Interface" height="300">
</a>
