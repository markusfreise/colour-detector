#!/bin/zsh
# Shoots the marketing screenshots of the native app into marketing/screenshots/<device>/<screen>.png,
# for the Figma plugin in marketing/figma-plugin. Debug build, launch arguments as in app/README.md.
#
#   marketing/shoot-screens.sh            iPhone, iPad and Mac
#   marketing/shoot-screens.sh iphone     one device (iphone | ipad | mac)
#
# Sample 6 = "Woman by a white wall", 8 colours; Simplify 0 and medium Details are the defaults.
set -euo pipefail

ROOT=${0:A:h:h}
APP=$ROOT/app
OUT=$ROOT/marketing/screenshots
BUNDLE=de.markusfreise.watercolourlove
DERIVED=$APP/build/mk
IPHONE=${IPHONE:-"iPhone 17 Pro Max"}
IPAD=${IPAD:-"iPad Pro 13-inch (M5)"}
WAIT=${WAIT:-6}

COMMON="-snapshot -pro -sample 6 -colours 8"
typeset -A SCREENS
SCREENS=(
  1a-photo      "-view original"
  1b-simplified "-view mixed"
  2-mix         "-view mixed -screen mix"
  3-settings    "-view mixed -screen settings"
  4a-paintbox   "-screen paintbox"
  4b-library    "-screen addcolour"
)
ORDER=(1a-photo 1b-simplified 2-mix 3-settings 4a-paintbox 4b-library)

udid() { xcrun simctl list devices available | grep -F "    $1 (" | head -1 | sed -E 's/.*\(([0-9A-F-]{36})\).*/\1/'; }

shoot_sim() {
  local key=$1 name=$2 landscape=$3
  local id=$(udid "$name")
  [[ -n $id ]] || { echo "FAILED: no simulator '$name'"; return 1; }
  echo "== $key ($name)"
  xcrun simctl boot "$id" 2>/dev/null || true
  xcodebuild -project "$APP/Watercolourlove.xcodeproj" -scheme Watercolourlove -configuration Debug \
    -destination "platform=iOS Simulator,id=$id" -derivedDataPath "$DERIVED" build -quiet
  # A fresh install: the paint box the app starts with, no saved pictures.
  xcrun simctl uninstall "$id" $BUNDLE 2>/dev/null || true
  xcrun simctl install "$id" "$DERIVED/Build/Products/Debug-iphonesimulator/Watercolourlove.app"
  xcrun simctl status_bar "$id" override --time 9:41 --batteryState charged --batteryLevel 100 \
    --wifiBars 3 --cellularMode active --cellularBars 4 --operatorName "" 2>/dev/null || true
  # A UI test (marketing/shooter) launches the app per screen; it can also turn the device,
  # which simctl cannot, and the simulator here runs without Simulator.app.
  local list=() screen
  for screen in $ORDER; do list+=("$screen=$COMMON ${SCREENS[$screen]}"); done
  mkdir -p "$OUT/$key"
  (cd "$ROOT/marketing/shooter" && xcodegen generate -q >/dev/null)
  TEST_RUNNER_SHOTS_OUT="$OUT/$key" TEST_RUNNER_SHOTS_LANDSCAPE=$landscape TEST_RUNNER_SHOTS_WAIT=$WAIT \
  TEST_RUNNER_SHOTS_LIST="${(j:|:)list}" \
    xcodebuild test -project "$ROOT/marketing/shooter/Shooter.xcodeproj" -scheme Shots \
      -destination "platform=iOS Simulator,id=$id" -derivedDataPath "$DERIVED-shooter" -quiet
  # The screen is captured in the device's own (portrait) orientation: turn landscape shots upright.
  if [[ $landscape == 1 ]]; then
    for screen in $ORDER; do
      local f="$OUT/$key/$screen.png"
      (( $(sips -g pixelHeight "$f" | awk '/pixelHeight/{print $2}') > $(sips -g pixelWidth "$f" | awk '/pixelWidth/{print $2}') )) && sips -r 270 "$f" >/dev/null
    done
  fi
  ls "$OUT/$key"
}

shoot_mac() {
  echo "== mac"
  xcodebuild -project "$APP/Watercolourlove.xcodeproj" -scheme Watercolourlove -configuration Debug \
    -destination "platform=macOS,arch=arm64" -derivedDataPath "$DERIVED" build -quiet \
    CODE_SIGN_IDENTITY=- CODE_SIGN_STYLE=Manual DEVELOPMENT_TEAM= PROVISIONING_PROFILE_SPECIFIER= CODE_SIGN_ENTITLEMENTS=
  # Ad-hoc signed, without entitlements: needs no profile (iCloud and Sign in with Apple are off).
  local app="$DERIVED/Build/Products/Debug/Watercolourlove.app"
  local tmp=$(getconf DARWIN_USER_TEMP_DIR)
  mkdir -p "$OUT/mac"
  for screen in $ORDER; do
    pkill -x Watercolourlove 2>/dev/null || true
    sleep 1
    # -snapshot writes every window as snapshot-<n>.png into the temporary folder: 0 is the main
    # window, a sheet (paint box, add colour) is a window of its own and is laid onto it here.
    rm -f "$tmp"/snapshot-*.png
    "$app/Contents/MacOS/Watercolourlove" ${=COMMON} ${=SCREENS[$screen]} >/dev/null 2>&1 &
    sleep $(( WAIT + 4 ))
    if [[ -f $tmp/snapshot-0.png ]]; then
      python3 - "$tmp" "$OUT/mac/$screen.png" <<'PY'
import glob, sys
from PIL import Image
tmp, out = sys.argv[1], sys.argv[2]
main = Image.open(f"{tmp}/snapshot-0.png").convert("RGB")
sheets = sorted(glob.glob(f"{tmp}/snapshot-*.png"))[1:]
for path in sheets[-1:]:
    sheet = Image.open(path).convert("RGB")
    title = 56  # the title bar at 2x
    shade = Image.new("RGB", main.size, (0, 0, 0))
    main = Image.blend(main, shade, 0.12)
    main.paste(sheet, ((main.width - sheet.width) // 2, title))
main.save(out)
PY
      echo "  $screen"
    else
      echo "  $screen FAILED: no snapshot"
    fi
  done
  pkill -x Watercolourlove 2>/dev/null || true
}

case ${1:-all} in
  iphone) shoot_sim iphone "$IPHONE" 0 ;;
  ipad) shoot_sim ipad "$IPAD" 1 ;;
  mac) shoot_mac ;;
  all) shoot_sim iphone "$IPHONE" 0; shoot_sim ipad "$IPAD" 1; shoot_mac ;;
esac
