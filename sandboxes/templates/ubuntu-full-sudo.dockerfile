# TEMPLATE DESCRIPTION: Ubuntu Full (Sudo, Python, Node.js, PHP, tools, tmux)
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

# Python 3 + pip + some popular
RUN apt-get update && apt-get install -y \
    python3 \
    python3-pip \
    python3-venv \
    python3-dev \
    build-essential \
    && ln -sf /usr/bin/python3 /usr/bin/python \
    && python3 -m pip install --upgrade pip \
    && python3 -m pip install --break-system-packages \
    requests \
    beautifulsoup4 \
    pandas \
    numpy \
    matplotlib \
    fastapi \
    sqlalchemy \
    psycopg2-binary \
    redis \
    aiohttp \
    click \
    && rm -rf /var/lib/apt/lists/*

# Node.js 20 + npm + some popular
RUN curl -fsSL https://deb.nodesource.com/setup_20.x | bash - \
    && apt-get install -y nodejs \
    && npm install -g \
    typescript \
    ts-node \
    nodemon \
    pm2 \
    express \
    axios \
    lodash \
    moment \
    chalk \
    commander \
    inquirer \
    @types/node \
    eslint \
    prettier \
    && rm -rf /var/lib/apt/lists/*

# PHP 8.2 + Composer
RUN add-apt-repository ppa:ondrej/php -y \
    && apt-get update \
    && apt-get install -y \
    php8.2-cli \
    php8.2-common \
    php8.2-curl \
    php8.2-mbstring \
    php8.2-xml \
    php8.2-zip \
    php8.2-mysql \
    php8.2-sqlite3 \
    && curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer \
    && rm -rf /var/lib/apt/lists/*

# Go (Just to be)
RUN wget https://go.dev/dl/go1.21.5.linux-amd64.tar.gz \
    && tar -C /usr/local -xzf go1.21.5.linux-amd64.tar.gz \
    && rm go1.21.5.linux-amd64.tar.gz
ENV PATH="/usr/local/go/bin:${PATH}"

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
    && echo 'echo "Available: $(python3 --version), Node.js 20, PHP 8.2, Go 1.21, Rust"' >> ~/.bashrc \
    && echo 'echo "Current user: $(whoami) (UID: $(id -u), GID: $(id -g))"' >> ~/.bashrc \
    && echo 'echo "Home permissions: $(ls -ld ~ | cut -d" " -f1,3,4)"' >> ~/.bashrc \
    && echo 'echo "Try: python --version, node --version, php --version"' >> ~/.bashrc \
    && echo 'cd /home/sandbox-user 2>/dev/null || true' >> ~/.bashrc

RUN mkdir -p /home/sandbox-user/.local/bin \
    && mkdir -p /home/sandbox-user/.npm-global \
    && mkdir -p /home/sandbox-user/.cargo \
    && mkdir -p /home/sandbox-user/.rustup \
    && mkdir -p /home/sandbox-user/go

# Force home directory
ENV HOME=/home/sandbox-user
WORKDIR /home/sandbox-user
ENV NPM_CONFIG_PREFIX=/home/sandbox-user/.npm-global
ENV CARGO_HOME=/home/sandbox-user/.cargo
ENV RUSTUP_HOME=/home/sandbox-user/.rustup
ENV GOPATH=/home/sandbox-user/go
ENV PATH="/home/sandbox-user/.local/bin:/home/sandbox-user/.npm-global/bin:/home/sandbox-user/.cargo/bin:${GOPATH}/bin:/usr/local/go/bin:${PATH}"

# tmux config: large scrollback buffer, no status bar noise
RUN echo 'set -g history-limit 10000' >> ~/.tmux.conf \
    && echo 'set -g status off' >> ~/.tmux.conf \
    && echo 'set -g default-terminal "screen-256color"' >> ~/.tmux.conf

# Tools live OUTSIDE /home/sandbox-user: the sandbox home is a bind mount
# from the host (empty on first start) that hides whatever the image put
# there. The home itself is seeded from /opt/sandbox-home (see the end).
# LSP Runner — universal language server manager
USER root
RUN HOME=/root git clone --depth 1 --branch main https://github.com/rnr1721/lsp-runner.git /opt/lsp-runner \
    && printf '#!/bin/bash\nexec python3 /opt/lsp-runner/lsp_runner.py "$@"\n' > /usr/local/bin/lsp-runner \
    && chmod 755 /usr/local/bin/lsp-runner

# Rust (just to be) — toolchain in /opt, owned by the sandbox user so cargo
# install still works at runtime.
ENV RUSTUP_HOME=/opt/rust CARGO_HOME=/opt/cargo
ENV PATH="/opt/cargo/bin:${PATH}"
RUN curl --proto '=https' --tlsv1.2 -sSf https://sh.rustup.rs | HOME=/root sh -s -- -y --no-modify-path \
    && rustup component add rust-analyzer \
    && chown -R ${HOST_UID}:${HOST_GID} /opt/rust /opt/cargo

# Pre-installed LSP servers (for speed), system-wide
# HOME=/root: caches must not land (root-owned) in the sandbox user's home.
# Retries: a single ECONNRESET from the registry used to fail the whole build.
RUN HOME=/root npm install -g --prefix /usr/local --fetch-retries=5 --fetch-retry-mintimeout=20000 --fetch-retry-maxtimeout=120000 intelephense typescript typescript-language-server pyright \
    && HOME=/root GOPATH=/tmp/gopath GOBIN=/usr/local/bin go install golang.org/x/tools/gopls@latest \
    && rm -rf /tmp/gopath /root/.npm /root/.cache \
    && echo 'LSP servers: intelephense (PHP), typescript-language-server (JS/TS), pyright (Python), gopls (Go), rust-analyzer (Rust)'
USER sandbox-user

# Snapshot of the prepared home (dotfiles, empty tool dirs). manager.sh copies
# it into the live home on create/reset with cp -n: nothing is overwritten.
USER root
RUN mkdir -p /opt/sandbox-home && cp -a /home/sandbox-user/. /opt/sandbox-home/
USER sandbox-user

CMD ["bash"]
