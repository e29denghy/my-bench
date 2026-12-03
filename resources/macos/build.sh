#!/bin/bash
set -euo pipefail
: "${1:?请指定本次构建的暂存目录}"
output=$(cd "$1" && pwd)
source_dir=$(cd "$(dirname "$0")" && pwd)
project=$(cd "$source_dir/../.." && pwd)
bundle="$output/我的工作台.app"
plist="$output/com.my-bench.web.plist"
iconset="$output/Workbench.iconset"
php_bin="${BENCH_PHP:-$(command -v php)}"
if [[ -x /opt/homebrew/opt/php@8.4/bin/php && -z "${BENCH_PHP:-}" ]]; then
    php_bin=/opt/homebrew/opt/php@8.4/bin/php
fi
[[ -x "$php_bin" && -f "$project/vendor/autoload.php" && -f "$project/public/build/manifest.json" ]]
mkdir "$bundle" "$iconset"
mkdir -p "$bundle/Contents/MacOS" "$bundle/Contents/Resources"
xcrun clang -fobjc-arc -fno-modules -Os -mmacosx-version-min=12.0 -framework AppKit -framework WebKit -framework UserNotifications \
    "$source_dir/Workbench.m" -o "$bundle/Contents/MacOS/Workbench"
sips -s format png "$source_dir/Icon.svg" --out "$output/icon.png" >/dev/null
for size in 16 32 128 256 512; do
    sips -z "$size" "$size" "$output/icon.png" --out "$iconset/icon_${size}x${size}.png" >/dev/null
    doubled=$((size * 2))
    sips -z "$doubled" "$doubled" "$output/icon.png" --out "$iconset/icon_${size}x${size}@2x.png" >/dev/null
done
iconutil -c icns "$iconset" -o "$bundle/Contents/Resources/Workbench.icns"
python3 - "$bundle" "$plist" "$project" "$php_bin" <<'PY'
from pathlib import Path
import plistlib
import sys
bundle, plist, project, php_bin = map(Path, sys.argv[1:])
with (bundle / 'Contents/Info.plist').open('wb') as stream:
    plistlib.dump({
        'CFBundleName': '我的工作台', 'CFBundleDisplayName': '我的工作台',
        'CFBundleIdentifier': 'com.my-bench.desktop', 'CFBundlePackageType': 'APPL',
        'CFBundleExecutable': 'Workbench', 'CFBundleIconFile': 'Workbench',
        'CFBundleVersion': '2', 'CFBundleShortVersionString': '1.1',
        'CFBundleDevelopmentRegion': 'zh_CN', 'LSMinimumSystemVersion': '12.0',
        'NSHighResolutionCapable': True, 'NSPrincipalClass': 'NSApplication',
        'NSAppTransportSecurity': {'NSAllowsLocalNetworking': True},
    }, stream)
with (plist.parent / 'com.my-bench.codex-worker.plist').open('wb') as stream:
    plistlib.dump({
        'Label': 'com.my-bench.codex-worker',
        'ProgramArguments': [str(php_bin), str(project / 'artisan'), 'queue:work', 'codex', '--queue=codex', '--tries=1', '--timeout=3660', '--sleep=3', '--max-time=3600', '--no-interaction'],
        'WorkingDirectory': str(project), 'RunAtLoad': True, 'KeepAlive': True, 'ThrottleInterval': 5,
        'EnvironmentVariables': {'HOME': str(Path.home()), 'PATH': str(Path.home() / '.local/bin') + ':/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin', 'LOG_CHANNEL': 'daily'},
    }, stream)
for name, command, seconds in [('knowledge-sync','bench:sync-local',3600), ('reminders','bench:notify',60)]:
    label = 'com.my-bench.' + name
    with (plist.parent / (label + '.plist')).open('wb') as stream:
        plistlib.dump({
            'Label': label, 'ProgramArguments': [str(php_bin), str(project/'artisan'), command, '--no-interaction'],
            'WorkingDirectory': str(project), 'RunAtLoad': True, 'StartInterval': seconds, 'ProcessType':'Background',
            'StandardErrorPath': str(project/'storage/logs'/(name+'-scheduler-error.log')),
            'EnvironmentVariables': {'HOME': str(Path.home()), 'LOG_CHANNEL':'daily'},
        },stream)
with plist.open('wb') as stream:
    plistlib.dump({
        'Label': 'com.my-bench.web',
        'ProgramArguments': [str(php_bin), '-S', '127.0.0.1:3000', str(project / 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],
        'WorkingDirectory': str(project / 'public'), 'RunAtLoad': True, 'KeepAlive': True,
        'ThrottleInterval': 3, 'ProcessType': 'Interactive',
        'EnvironmentVariables': {'HOME': str(Path.home()), 'PATH': str(php_bin.parent) + ':/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin',
            'APP_URL': 'http://127.0.0.1:3000', 'APP_DEBUG': 'false', 'LOG_CHANNEL': 'daily',
        },
    }, stream)
PY
codesign --force --sign - "$bundle"
codesign --verify --strict "$bundle"
plutil -lint "$bundle/Contents/Info.plist" "$plist" "$output/com.my-bench.codex-worker.plist" "$output/com.my-bench.knowledge-sync.plist" "$output/com.my-bench.reminders.plist"
