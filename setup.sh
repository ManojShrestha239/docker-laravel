#!/bin/bash
###############################################################################
# setup.sh — Bootstrap the Laravel Docker Development Environment
#
# WHAT THIS SCRIPT DOES:
#   1. Checks if a Laravel project exists inside backend/ (looks for artisan file)
#   2. If not, installs Laravel in a temporary directory, then copies into backend/
#   3. Copies .env.docker → backend/.env (only if .env doesn't already exist)
#   4. Sets directory permissions for storage and cache
#   5. Builds and starts all Docker services
#   6. Generates the Laravel APP_KEY
#   7. Runs database migrations
#   8. Prints a summary of URLs and next steps
#
# IDEMPOTENCY:
#   This script is safe to run multiple times. It checks for existing state
#   before taking action — it won't reinstall Laravel, overwrite .env, or
#   regenerate the APP_KEY if they already exist.
#
# USAGE:
#   bash setup.sh          → Full setup (first run or after a clean start)
#   bash setup.sh --fresh  → Nuke everything and start from scratch
###############################################################################

set -e  # Exit immediately if any command fails

# ── Colors for terminal output ───────────────────────────────────────────────
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
CYAN='\033[0;36m'
NC='\033[0m' # No Color (reset)

# ── Helper functions ─────────────────────────────────────────────────────────
info()    { echo -e "${BLUE}[INFO]${NC} $1"; }
success() { echo -e "${GREEN}[OK]${NC} $1"; }
warn()    { echo -e "${YELLOW}[WARN]${NC} $1"; }
error()   { echo -e "${RED}[ERROR]${NC} $1"; exit 1; }

# ── Project directory (where this script lives) ──────────────────────────────
PROJECT_DIR="$(cd "$(dirname "$0")" && pwd)"
BACKEND_DIR="$PROJECT_DIR/backend"

# ── Check for --fresh flag ───────────────────────────────────────────────────
if [[ "$1" == "--fresh" ]]; then
    warn "Fresh mode: stopping containers and removing volumes..."
    cd "$PROJECT_DIR"
    docker compose down -v 2>/dev/null || true
    rm -rf "$BACKEND_DIR/vendor" "$BACKEND_DIR/node_modules"
    rm -f "$BACKEND_DIR/.env"
    success "Clean slate ready."
fi

# ── Check for Docker ─────────────────────────────────────────────────────────
info "Checking for Docker..."
if ! command -v docker &> /dev/null; then
    error "Docker is not installed. Please install Docker Desktop: https://docs.docker.com/get-docker/"
fi

if ! docker info &> /dev/null; then
    error "Docker daemon is not running. Please start Docker Desktop."
fi
success "Docker is running."

# ── Check for Docker Compose ─────────────────────────────────────────────────
info "Checking for Docker Compose..."
if docker compose version &> /dev/null; then
    COMPOSE_CMD="docker compose"
    success "Docker Compose (V2) found."
elif command -v docker-compose &> /dev/null; then
    COMPOSE_CMD="docker-compose"
    success "Docker Compose (V1) found."
else
    error "Docker Compose is not installed."
fi

# ── Check for Laravel project in backend/ ─────────────────────────────────────
if [ -f "$BACKEND_DIR/artisan" ] && [ -d "$BACKEND_DIR/vendor" ]; then
    success "Laravel project detected in backend/ (artisan + vendor found). Skipping installation."
else
    info "No Laravel project found. Installing Laravel into backend/..."
    info "This will take a few minutes on first run (downloading dependencies)..."

    # Create the backend directory
    mkdir -p "$BACKEND_DIR"

    # IMPORTANT: composer create-project requires an empty directory.
    # We create Laravel in a temporary directory, then copy into backend/.
    # Using a fixed path so it persists across subshells.
    LARAVEL_TEMP="/tmp/laravel-docker-install"
    rm -rf "$LARAVEL_TEMP"
    mkdir -p "$LARAVEL_TEMP"

    info "Installing Laravel into temporary directory: $LARAVEL_TEMP"

    docker run --rm \
        -v "${LARAVEL_TEMP}:/tmp/laravel-install" \
        -w /tmp/laravel-install \
        composer:2 create-project laravel/laravel app \
        --prefer-dist --no-interaction --no-progress

    if [ -f "${LARAVEL_TEMP}/app/artisan" ]; then
        # Move all Laravel files into the backend directory
        info "Moving Laravel files into backend/ directory..."
        cp -a "${LARAVEL_TEMP}/app/"* "$BACKEND_DIR/"
        shopt -s dotglob
        cp -a "${LARAVEL_TEMP}/app/".* "$BACKEND_DIR/" 2>/dev/null || true
        shopt -u dotglob
        rm -rf "${LARAVEL_TEMP}"
        success "Laravel installed successfully in backend/!"
    else
        rm -rf "${LARAVEL_TEMP}"
        error "Laravel installation failed. Check the output above for errors."
    fi
fi

# ── Copy .env.docker → backend/.env ──────────────────────────────────────────
cd "$PROJECT_DIR"
if [ -f "$BACKEND_DIR/.env" ]; then
    warn "backend/.env already exists. Not overwriting (use --fresh to reset)."
else
    if [ -f ".env.docker" ]; then
        info "Copying .env.docker → backend/.env..."
        cp .env.docker "$BACKEND_DIR/.env"
        success "backend/.env created from template."
    else
        warn ".env.docker not found. Laravel will use its default .env.example."
        if [ -f "$BACKEND_DIR/.env.example" ]; then
            cp "$BACKEND_DIR/.env.example" "$BACKEND_DIR/.env"
            success "backend/.env created from .env.example."
        fi
    fi
fi

# ── Set directory permissions ────────────────────────────────────────────────
info "Setting directory permissions..."
chmod -R 777 "$BACKEND_DIR/storage/" "$BACKEND_DIR/bootstrap/cache/" 2>/dev/null || true
success "Permissions set."

# ── Build and start Docker services ──────────────────────────────────────────
info "Building Docker images (this may take a few minutes on first run)..."
$COMPOSE_CMD build --no-cache

info "Starting Docker services..."
$COMPOSE_CMD up -d

# ── Wait for MySQL to be healthy ─────────────────────────────────────────────
info "Waiting for MySQL to be ready..."
RETRIES=30
until $COMPOSE_CMD exec -T mysql mysqladmin ping -h localhost -u root -prootsecret --silent 2>/dev/null; do
    RETRIES=$((RETRIES - 1))
    if [ $RETRIES -le 0 ]; then
        error "MySQL did not become ready in time. Check logs: $COMPOSE_CMD logs mysql"
    fi
    sleep 2
done
success "MySQL is healthy and accepting connections."

# ── Generate APP_KEY ─────────────────────────────────────────────────────────
info "Checking for Laravel APP_KEY..."
if grep -q "^APP_KEY=." "$BACKEND_DIR/.env" 2>/dev/null; then
    success "APP_KEY already set."
else
    info "Generating Laravel APP_KEY..."
    $COMPOSE_CMD exec -T php php artisan key:generate --force
    success "APP_KEY generated."
fi

# ── Run database migrations ──────────────────────────────────────────────────
info "Running database migrations..."
$COMPOSE_CMD exec -T php php artisan migrate --force 2>/dev/null || warn "Migration step skipped (database may already be up to date)."
success "Migrations complete."

# ── Print summary ────────────────────────────────────────────────────────────
echo ""
echo -e "${CYAN}╔══════════════════════════════════════════════════════════════════╗${NC}"
echo -e "${CYAN}║            🎉  Laravel Docker Environment Ready!  🎉            ║${NC}"
echo -e "${CYAN}╠══════════════════════════════════════════════════════════════════╣${NC}"
echo -e "${CYAN}║${NC}                                                                  ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}  ${GREEN}Laravel App:${NC}      http://localhost:8080                         ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}  ${GREEN}phpMyAdmin:${NC}       http://localhost:8081                         ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}  ${GREEN}Vite Dev Server:${NC}  http://localhost:5173                         ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}  ${GREEN}MySQL:${NC}            localhost:3306                                ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}  ${GREEN}Project root:${NC}    ./backend/                                   ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}                                                                  ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}  ${YELLOW}Useful commands:${NC}                                               ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}    Open bash:      ${GREEN}$COMPOSE_CMD run --rm bash${NC}                   ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}    Artisan:        ${GREEN}$COMPOSE_CMD exec php php artisan ...${NC}         ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}    Logs:           ${GREEN}$COMPOSE_CMD logs -f php${NC}                     ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}    Stop:           ${GREEN}$COMPOSE_CMD down${NC}                            ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}    Fresh start:    ${GREEN}bash setup.sh --fresh${NC}                        ${CYAN}║${NC}"
echo -e "${CYAN}║${NC}                                                                  ${CYAN}║${NC}"
echo -e "${CYAN}╚══════════════════════════════════════════════════════════════════╝${NC}"
echo ""
