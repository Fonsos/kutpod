#!/usr/bin/env bash
# ============================================================================
# KutPod · Asistente Interactivo de Migración de Base de Datos
# Soporta todas las direcciones entre: SQLite <-> PostgreSQL <-> MariaDB/MySQL
# ============================================================================

set -u

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
DB_CONFIG_FILE="${ROOT_DIR}/storage/db.php"
DATA_MIGRATOR="${SCRIPT_DIR}/migrate-db-data.php"

TITLE="KutPod · Migrador de Base de Datos"

if [[ "${EUID}" -ne 0 ]]; then
    if command -v sudo >/dev/null 2>&1; then
        echo "Se requieren permisos de administrador (root) para instalar paquetes y gestionar servicios."
        exec sudo -E bash "$0" "$@"
    else
        echo "Error: Ejecuta este asistente como root." >&2
        exit 1
    fi
fi

UI_BACKEND="ansi"
if command -v whiptail >/dev/null 2>&1; then
    UI_BACKEND="whiptail"
elif command -v dialog >/dev/null 2>&1; then
    UI_BACKEND="dialog"
fi

ui_msg() {
    local text="$1"
    if [[ "${UI_BACKEND}" == "whiptail" ]]; then
        whiptail --title "${TITLE}" --msgbox "${text}" 16 72
    elif [[ "${UI_BACKEND}" == "dialog" ]]; then
        dialog --title "${TITLE}" --msgbox "${text}" 16 72
        clear
    else
        echo ""
        echo "=================================================================="
        echo "  ${TITLE}"
        echo "=================================================================="
        echo -e "${text}"
        echo "------------------------------------------------------------------"
        read -rp "Presiona [Enter] para continuar..." _
    fi
}

ui_yesno() {
    local text="$1"
    if [[ "${UI_BACKEND}" == "whiptail" ]]; then
        whiptail --title "${TITLE}" --yesno "${text}" 14 72
        return $?
    elif [[ "${UI_BACKEND}" == "dialog" ]]; then
        dialog --title "${TITLE}" --yesno "${text}" 14 72
        local rc=$?
        clear
        return $rc
    else
        echo ""
        echo -e "${text}"
        read -rp "¿Continuar? [S/n]: " ans
        [[ -z "${ans}" || "${ans}" =~ ^[SsYy]$ ]]
    fi
}

ui_menu() {
    local prompt="$1"
    shift
    local -a items=("$@")
    if [[ "${UI_BACKEND}" == "whiptail" ]]; then
        whiptail --title "${TITLE}" --menu "${prompt}" 16 72 6 "${items[@]}" 3>&1 1>&2 2>&3
        return $?
    elif [[ "${UI_BACKEND}" == "dialog" ]]; then
        local choice
        choice=$(dialog --title "${TITLE}" --menu "${prompt}" 16 72 6 "${items[@]}" 3>&1 1>&2 2>&3)
        local rc=$?
        clear
        printf '%s' "${choice}"
        return $rc
    else
        echo "" >&2
        printf '%b\n' "${prompt}" >&2
        local i=0
        local -a keys=()
        while [[ $i -lt ${#items[@]} ]]; do
            local k="${items[$i]}"
            local v="${items[$((i+1))]}"
            keys+=("$k")
            echo "  $(( ${#keys[@]} ))) [${k}] ${v}" >&2
            i=$((i+2))
        done
        local sel
        while true; do
            read -rp "Elige una opción (1-${#keys[@]}): " sel >&2
            if [[ "${sel}" =~ ^[0-9]+$ ]] && (( sel >= 1 && sel <= ${#keys[@]} )); then
                printf '%s' "${keys[$((sel-1))]}"
                return 0
            fi
            echo "Opción inválida." >&2
        done
    fi
}

ui_input() {
    local prompt="$1"
    local default_val="$2"
    if [[ "${UI_BACKEND}" == "whiptail" ]]; then
        whiptail --title "${TITLE}" --inputbox "${prompt}" 11 72 "${default_val}" 3>&1 1>&2 2>&3
        return $?
    elif [[ "${UI_BACKEND}" == "dialog" ]]; then
        local out
        out=$(dialog --title "${TITLE}" --inputbox "${prompt}" 11 72 "${default_val}" 3>&1 1>&2 2>&3)
        local rc=$?
        clear
        printf '%s' "${out}"
        return $rc
    else
        local out
        read -rp "${prompt} [${default_val}]: " out >&2
        printf '%s' "${out:-$default_val}"
    fi
}

ui_password() {
    local prompt="$1"
    if [[ "${UI_BACKEND}" == "whiptail" ]]; then
        whiptail --title "${TITLE}" --passwordbox "${prompt}" 11 72 3>&1 1>&2 2>&3
        return $?
    elif [[ "${UI_BACKEND}" == "dialog" ]]; then
        local out
        out=$(dialog --title "${TITLE}" --passwordbox "${prompt}" 11 72 3>&1 1>&2 2>&3)
        local rc=$?
        clear
        printf '%s' "${out}"
        return $rc
    else
        local out
        read -rsp "${prompt}: " out >&2
        echo "" >&2
        printf '%s' "${out}"
    fi
}

CURRENT_DRIVER="sqlite"
if [[ -f "${DB_CONFIG_FILE}" ]]; then
    CURRENT_DRIVER="$(php -r "\$c = @include '${DB_CONFIG_FILE}'; echo is_array(\$c) ? (\$c['driver'] ?? 'sqlite') : 'sqlite';" 2>/dev/null || echo "sqlite")"
fi

TARGET_DRIVER="$(ui_menu "Motor actual de KutPod: ${CURRENT_DRIVER}\n\nElige el motor de base de datos de destino:" \
    "sqlite" "SQLite3 (archivo local)" \
    "pgsql"  "PostgreSQL" \
    "mysql"  "MariaDB / MySQL")" || exit 0

if [[ "${TARGET_DRIVER}" == "${CURRENT_DRIVER}" ]]; then
    ui_msg "KutPod ya está usando '${CURRENT_DRIVER}'. No es necesario migrar."
    exit 0
fi

PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null || echo "")"

install_pkg_if_needed() {
    local pkg="$1"
    if ! dpkg -s "$pkg" >/dev/null 2>&1; then
        apt-get update -y -qq >/dev/null 2>&1 || true
        DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$pkg"
    fi
}

if [[ "${TARGET_DRIVER}" == "sqlite" ]]; then
    TARGET_PATH="$(ui_input "Ruta del archivo SQLite de destino:" "${ROOT_DIR}/storage/kutpod.db")" || exit 0
    if command -v apt-get >/dev/null 2>&1 && [[ -n "${PHP_VER}" ]]; then
        install_pkg_if_needed "php${PHP_VER}-sqlite3" || install_pkg_if_needed "php-sqlite3" || true
    fi
    ui_yesno "Se migrarán todos los datos de ${CURRENT_DRIVER} a SQLite (${TARGET_PATH})." || exit 0
    php "${DATA_MIGRATOR}" --target-driver=sqlite --target-path="${TARGET_PATH}" --yes || {
        ui_msg "Error durante la migración. Revisa la salida en terminal."
        exit 1
    }
else
    DEFAULT_PORT="5432"
    [[ "${TARGET_DRIVER}" == "mysql" ]] && DEFAULT_PORT="3306"
    TARGET_HOST="$(ui_input "Host del servidor ${TARGET_DRIVER}:" "127.0.0.1")" || exit 0
    TARGET_PORT="$(ui_input "Puerto:" "${DEFAULT_PORT}")" || exit 0
    TARGET_NAME="$(ui_input "Nombre de la base de datos:" "kutpod")" || exit 0
    TARGET_USER="$(ui_input "Usuario:" "kutpod")" || exit 0
    TARGET_PASS="$(ui_password "Contraseña (vacío para generar aleatoria si es local)")" || exit 0
    if [[ -z "${TARGET_PASS}" ]]; then
        TARGET_PASS="$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 20)"
    fi

    if command -v apt-get >/dev/null 2>&1; then
        if [[ "${TARGET_DRIVER}" == "pgsql" ]]; then
            [[ -n "${PHP_VER}" ]] && (install_pkg_if_needed "php${PHP_VER}-pgsql" || install_pkg_if_needed "php-pgsql" || true)
            if [[ "${TARGET_HOST}" == "127.0.0.1" || "${TARGET_HOST}" == "localhost" ]]; then
                install_pkg_if_needed postgresql
                systemctl enable --now postgresql >/dev/null 2>&1 || true
                su - postgres -c "psql -tc \"SELECT 1 FROM pg_roles WHERE rolname='${TARGET_USER}'\" | grep -q 1 || psql -c \"CREATE USER \\\"${TARGET_USER}\\\" WITH PASSWORD '${TARGET_PASS}';\"" >/dev/null 2>&1 || true
                su - postgres -c "psql -tc \"SELECT 1 FROM pg_database WHERE datname='${TARGET_NAME}'\" | grep -q 1 || psql -c \"CREATE DATABASE \\\"${TARGET_NAME}\\\" OWNER \\\"${TARGET_USER}\\\";\"" >/dev/null 2>&1 || true
            fi
        else
            [[ -n "${PHP_VER}" ]] && (install_pkg_if_needed "php${PHP_VER}-mysql" || install_pkg_if_needed "php-mysql" || true)
            if [[ "${TARGET_HOST}" == "127.0.0.1" || "${TARGET_HOST}" == "localhost" ]]; then
                install_pkg_if_needed mariadb-server
                systemctl enable --now mariadb >/dev/null 2>&1 || true
                mariadb -e "CREATE DATABASE IF NOT EXISTS \`${TARGET_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" >/dev/null 2>&1 || true
                mariadb -e "CREATE USER IF NOT EXISTS '${TARGET_USER}'@'127.0.0.1' IDENTIFIED BY '${TARGET_PASS}';" >/dev/null 2>&1 || true
                mariadb -e "CREATE USER IF NOT EXISTS '${TARGET_USER}'@'localhost' IDENTIFIED BY '${TARGET_PASS}';" >/dev/null 2>&1 || true
                mariadb -e "GRANT ALL PRIVILEGES ON \`${TARGET_NAME}\`.* TO '${TARGET_USER}'@'127.0.0.1'; GRANT ALL PRIVILEGES ON \`${TARGET_NAME}\`.* TO '${TARGET_USER}'@'localhost'; FLUSH PRIVILEGES;" >/dev/null 2>&1 || true
            fi
        fi
    fi

    ui_yesno "Se migrarán todos los datos de ${CURRENT_DRIVER} a ${TARGET_DRIVER} (${TARGET_NAME}@${TARGET_HOST})." || exit 0
    php "${DATA_MIGRATOR}" \
        --target-driver="${TARGET_DRIVER}" \
        --target-host="${TARGET_HOST}" \
        --target-port="${TARGET_PORT}" \
        --target-name="${TARGET_NAME}" \
        --target-user="${TARGET_USER}" \
        --target-pass="${TARGET_PASS}" \
        --yes || {
        ui_msg "Error durante la migración. Revisa la salida en terminal."
        exit 1
    }
fi

chown www-data:www-data "${ROOT_DIR}/storage/db.php" 2>/dev/null || true
chmod 600 "${ROOT_DIR}/storage/db.php" 2>/dev/null || true
systemctl restart "php*-fpm" >/dev/null 2>&1 || true

ui_msg "Migración de KutPod completada a '${TARGET_DRIVER}'.\nConfiguración guardada en: ${DB_CONFIG_FILE}"
