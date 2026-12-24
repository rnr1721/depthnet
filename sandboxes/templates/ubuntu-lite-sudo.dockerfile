# TEMPLATE DESCRIPTION: Ubuntu Light (Sudo, Base tools, tmux)
FROM ubuntu:22.04

ARG HOST_UID=1000
ARG HOST_GID=1000

# Turn off interactive requests
ENV DEBIAN_FRONTEND=noninteractive

# Main toolbox
RUN apt-get update && apt-get install -y \
    curl \
    wget \
    git \
    vim \
    nano \
    tmux \
    htop \
    tree \
    sshpass \
    jq \
    unzip \
    zip \
    sudo \
    build-essential \
    software-properties-common \
    ca-certificates \
    gnupg \
    lsb-release \
    && rm -rf /var/lib/apt/lists/*

# Dev toolbox
RUN apt-get update && apt-get install -y \
    sqlite3 \
    redis-tools \
    postgresql-client \
    mysql-client \
    && rm -rf /var/lib/apt/lists/*

# Create a group and user (rights will be overridden via --user)
RUN groupadd -g ${HOST_GID} sandbox-group 2>/dev/null || true
RUN useradd -u ${HOST_UID} -g ${HOST_GID} -m -s /bin/bash sandbox-user \
    && echo "sandbox-user:sandbox123" | chpasswd \
    && usermod -aG sudo sandbox-user \
    && echo "sandbox-user ALL=(ALL) NOPASSWD:ALL" >> /etc/sudoers \
    && echo "Defaults !requiretty" >> /etc/sudoers

# User workspace
USER sandbox-user
WORKDIR /home/sandbox-user

# Create .bashrc with correct permissions
RUN echo 'alias ll="ls -la"' >> ~/.bashrc \
    && echo 'alias la="ls -A"' >> ~/.bashrc \
    && echo 'alias l="ls -CF"' >> ~/.bashrc \
    && echo 'alias ..="cd .."' >> ~/.bashrc \
    && echo 'alias ...="cd ../.."' >> ~/.bashrc \
    && echo 'alias tree="tree -C"' >> ~/.bashrc

# PS1 prompt: user@host:path time $/# (no colors — readable by AI)
RUN printf '%s\n' 'export PS1="\u@\h:\w \t \\$ "' >> ~/.bashrc

# Welcome message
RUN echo 'echo "Welcome to AI Sandbox!"' >> ~/.bashrc \
    && echo 'echo "Available: Base tools + sudo access"' >> ~/.bashrc \
    && echo 'echo "Current user: $(whoami) (UID: $(id -u), GID: $(id -g))"' >> ~/.bashrc \
    && echo 'echo "Home permissions: $(ls -ld ~ | cut -d" " -f1,3,4)"' >> ~/.bashrc \
    && echo 'echo "Try: git --version, curl --version, sqlite3 --version"' >> ~/.bashrc \
    && echo 'cd /home/sandbox-user 2>/dev/null || true' >> ~/.bashrc

USER sandbox-user

# Force home directory
ENV HOME=/home/sandbox-user
WORKDIR /home/sandbox-user

# tmux config: large scrollback buffer, no status bar noise
RUN echo 'set -g history-limit 10000' >> ~/.tmux.conf \
    && echo 'set -g status off' >> ~/.tmux.conf \
    && echo 'set -g default-terminal "screen-256color"' >> ~/.tmux.conf

# Python 3 (needed for lsp-runner)
RUN sudo apt-get update && sudo apt-get install -y \
    python3 \
    && sudo ln -sf /usr/bin/python3 /usr/bin/python \
    && sudo rm -rf /var/lib/apt/lists/*

# Tools live OUTSIDE /home/sandbox-user: the sandbox home is a bind mount
# from the host (empty on first start) that hides whatever the image put
# there. The home itself is seeded from /opt/sandbox-home (see the end).
# LSP Runner — universal language server manager
USER root
RUN HOME=/root git clone --depth 1 --branch main https://github.com/rnr1721/lsp-runner.git /opt/lsp-runner \
    && printf '#!/bin/bash\nexec python3 /opt/lsp-runner/lsp_runner.py "$@"\n' > /usr/local/bin/lsp-runner \
    && chmod 755 /usr/local/bin/lsp-runner

# Python language server for the LSP. The pip package brings its own
# Node.js and pyright on first run — done here, into /opt, so the first
# LSP start in a sandbox doesn't wait for a download (adds ~100 MB).
ENV PYRIGHT_PYTHON_CACHE_DIR=/opt/pyright
RUN apt-get update && apt-get install -y python3-pip && rm -rf /var/lib/apt/lists/* \
    && HOME=/root python3 -m pip install --no-cache-dir pyright \
    && (HOME=/root pyright --version || true) \
    && mkdir -p /opt/pyright && chown -R ${HOST_UID}:${HOST_GID} /opt/pyright \
    && echo 'LSP servers: pyright (Python)'
USER sandbox-user

# Snapshot of the prepared home (dotfiles, empty tool dirs). manager.sh copies
# it into the live home on create/reset with cp -n: nothing is overwritten.
USER root
RUN mkdir -p /opt/sandbox-home && cp -a /home/sandbox-user/. /opt/sandbox-home/
USER sandbox-user

CMD ["bash"]
