#!/bin/sh
set -eu

source_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
bundle=${1:?"Вкажіть шлях до нового пакета DOM CRM Dispatch.app"}
if [ -e "$bundle" ]; then
    echo "Шлях для збірки вже існує." >&2
    exit 1
fi

mkdir -p "$bundle/Contents/MacOS"
cp "$source_dir/Info.plist" "$bundle/Contents/Info.plist"
MACOSX_DEPLOYMENT_TARGET=13.0 xcrun swiftc -swift-version 5 -parse-as-library -O \
    -module-cache-path "${TMPDIR:-/tmp}/domcrm-drop-swift-cache" \
    "$source_dir/DropDispatchApp.swift" "$source_dir/TelegramComposer.swift" "$source_dir/HandoffRequest.swift" \
    -o "$bundle/Contents/MacOS/DOMCRMDispatch"
codesign --force --sign - --identifier ua.domcrm.DropDispatch "$bundle"
codesign --verify --strict "$bundle"
