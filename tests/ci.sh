#!/usr/bin/env bash
#
# HotoPay - CI 진입점
#
# Copyright (c) Waterticket
#
# 빈 체크아웃에서 라이믹스 설치 → hotopay 설치 → 정적 검사 → 테스트까지 한 번에 돌린다.
# GitHub Actions(.github/workflows/test.yml)는 이 스크립트 하나만 부르면 된다.
#
#   HP_DB_HOST=127.0.0.1 HP_DB_USER=root HP_DB_PASS=root \
#   HP_DB_NAME=rhymix_test bash modules/hotopay/tests/ci.sh
#
# HP_CACHE=off 또는 HP_CACHE=memcached로 캐시 설정을 고른다(tests/bootstrap.php).
# 인자는 run.php에 그대로 넘긴다. (예: ci.sh Unit)
#
# 이미 설치된 사이트에서 돌리면 설치를 건너뛰고 그 사이트를 그대로 쓴다. 운영 사이트에서는 돌리지 않는다(tests/README.md).
#
# 이 스크립트의 원칙은 하나다: **조용히 성공하지 않는다.**
# 단계마다 검사한 대상이 실제로 있었는지 확인하고, 확인되지 않으면 그 자리에서 1로 끝낸다.

set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BASE_DIR="$(cd "${SCRIPT_DIR}/../../.." && pwd)"
cd "${BASE_DIR}"

export MODULE_DIR="modules/hotopay"

fail() {
    echo
    echo "❌ 실패: $*"
    exit 1
}

# 어느 줄에서 무엇이 깨졌는지 남기지 않으면, 조용히 끝난 CI와 구분이 되지 않는다.
trap 'fail "예상치 못한 오류로 중단했습니다 (ci.sh:${LINENO})"' ERR

WORK_DIR="$(mktemp -d)"
export WORK_DIR
trap 'rm -rf "${WORK_DIR}"' EXIT

export HP_DB_HOST="${HP_DB_HOST:-127.0.0.1}"
export HP_DB_PORT="${HP_DB_PORT:-3306}"
export HP_DB_USER="${HP_DB_USER:-root}"
export HP_DB_PASS="${HP_DB_PASS:-}"
export HP_DB_NAME="${HP_DB_NAME:-rhymix_test}"
export HP_DB_PREFIX="${HP_DB_PREFIX:-rx_}"

echo "== 환경 =="
command -v php > /dev/null || fail "php 실행 파일을 찾을 수 없습니다."
php -r 'echo "PHP ", PHP_VERSION, "\n";'

# 라이믹스 안에 모듈이 얹혀 있지 않으면 그 뒤 검사는 전부 "대상 0개 통과"가 된다.
[ -f "common/autoload.php" ] || fail "라이믹스 루트가 아닙니다: ${BASE_DIR}"
[ -f "${MODULE_DIR}/conf/info.xml" ] || fail "${MODULE_DIR} 가 없습니다. 라이믹스의 modules/ 아래에 모듈을 두었는지 확인하세요."

# 없는 확장은 한참 뒤 엉뚱한 오류로 드러난다. 여기서 이름을 대고 끊는다.
for ext in pdo_mysql mbstring simplexml json curl sodium gd; do
    # grep -q는 찾자마자 끝나 php가 SIGPIPE로 죽고, pipefail이 이를 "확장 없음"으로 읽는다.
    php -m | grep -ix "${ext}" > /dev/null || fail "PHP 확장 ${ext} 가 없습니다."
done

echo "캐시: ${HP_CACHE:-사이트 설정}"
if [ -f "files/config/config.php" ]; then
    echo "DB: 기존 사이트 설정(files/config/config.php) 사용"
else
    echo "DB: ${HP_DB_USER}@${HP_DB_HOST}:${HP_DB_PORT}/${HP_DB_NAME} (prefix ${HP_DB_PREFIX})"
    php -r '
$dsn = sprintf("mysql:host=%s;port=%d;dbname=%s", getenv("HP_DB_HOST"), (int)getenv("HP_DB_PORT"), getenv("HP_DB_NAME"));
try {
    $pdo = new PDO($dsn, getenv("HP_DB_USER"), getenv("HP_DB_PASS"), [PDO::ATTR_TIMEOUT => 10]);
    echo "  접속 OK (", $pdo->query("SELECT VERSION()")->fetchColumn(), ")\n";
} catch (Throwable $e) {
    fwrite(STDERR, "  " . $e->getMessage() . "\n");
    exit(1);
}
' || fail "DB에 접속하지 못했습니다. 서비스 컨테이너와 HP_DB_* 값을 확인하세요."
fi
echo

# 지정한 디렉터리의 PHP 파일을 모두 검사한다. 오류가 없는 파일의 출력은 숨긴다.
lint() {
    find "$1" -name '*.php' -print0 | xargs -0 -n 1 -P 8 sh -c 'php -l "$1" > "${WORK_DIR}/lint.$$" 2>&1 || { cat "${WORK_DIR}/lint.$$"; exit 1; }' _
}

echo "== 정적 검사 =="
PHP_COUNT="$(find "${MODULE_DIR}" -name '*.php' | wc -l)"
[ "${PHP_COUNT}" -gt 0 ] || fail "검사할 PHP 파일이 하나도 없습니다. 체크아웃이 비어 있는지 확인하세요."
lint "${MODULE_DIR}" || fail "PHP 문법 오류가 있습니다."
echo "  PHP 문법 OK (${PHP_COUNT}개)"

# 스키마·쿼리 XML이 깨져 있으면 런타임에야 드러난다.
php -r '
$isFailed = false;
$total = 0;
foreach (["schemas", "queries", "conf", "lang", "skins/*"] as $group) {
    $files = glob(getenv("MODULE_DIR") . "/{$group}/*.xml");
    if (!$files) { echo "  XML 없음: {$group}/\n"; $isFailed = true; }
    foreach ($files as $file) {
        if (!@simplexml_load_file($file)) { echo "  XML 오류: {$file}\n"; $isFailed = true; }
    }
    $total += count($files);
}
if (!$isFailed) { echo "  XML OK ({$total}개)\n"; }
exit($isFailed ? 1 : 0);
' || fail "XML 검사에 실패했습니다."

# 템플릿 오류는 그 화면을 열어야 드러난다. 라이믹스의 파서로 변환한 결과가 올바른 PHP인지 확인한다.
# 라이믹스의 예외 처리기는 오류를 출력하고 0으로 끝내므로, 변환한 파일의 수도 함께 비교한다.
mkdir "${WORK_DIR}/templates"
php -r '
require "common/autoload.php";
// 아직 설치하지 않은 라이믹스에서는 Context::init()을 호출할 수 없으므로, 템플릿 객체에 필요한 값만 채운다.
defined("RX_BASEURL") || define("RX_BASEURL", "/");
$property = new ReflectionProperty(Context::class, "_current_request");
// PHP 8.1부터는 필요하지 않고, 8.5부터는 호출하면 사용 중단 알림이 발생한다.
if (PHP_VERSION_ID < 80100) { $property->setAccessible(true); }
$property->setValue(null, new Rhymix\Framework\Request());
$count = 0;
foreach ([getenv("MODULE_DIR") . "/tpl", ...glob(getenv("MODULE_DIR") . "/skins/*", GLOB_ONLYDIR)] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== "html" || trim(file_get_contents($file)) === "") { continue; }
        $template = new Rhymix\Framework\Template($file->getPath(), $file->getFilename());
        $content = (new Rhymix\Framework\Parsers\Template\TemplateParser_v1())->convert(trim(file_get_contents($file)) . "\n", $template);
        file_put_contents(getenv("WORK_DIR") . "/templates/" . strtr($file->getPathname(), "/", "_") . ".php", $content);
        $count++;
    }
}
file_put_contents(getenv("WORK_DIR") . "/template_count", $count);
' || fail "템플릿을 변환하지 못했습니다."
TEMPLATE_COUNT="$(find "${MODULE_DIR}/tpl" "${MODULE_DIR}/skins" -name '*.html' -exec grep -l '[^[:space:]]' {} + | wc -l)"
[ "${TEMPLATE_COUNT}" -gt 0 ] || fail "검사할 템플릿이 하나도 없습니다."
[ "$(cat "${WORK_DIR}/template_count" 2> /dev/null)" = "${TEMPLATE_COUNT}" ] || fail "템플릿 ${TEMPLATE_COUNT}개를 모두 변환하지 못했습니다."
lint "${WORK_DIR}/templates" || fail "템플릿을 변환한 PHP에 문법 오류가 있습니다."
echo "  템플릿 OK (${TEMPLATE_COUNT}개)"
echo

echo "== 테스트 =="
# 종료 코드만 믿지 않고, run.php가 끝까지 실행되었다는 표식을 함께 확인한다.
LOG="${WORK_DIR}/run.log"
trap - ERR
set +e
php "${MODULE_DIR}/tests/run.php" "$@" 2>&1 | tee "${LOG}"
RC=${PIPESTATUS[0]}
set -e
trap 'fail "예상치 못한 오류로 중단했습니다 (ci.sh:${LINENO})"' ERR

if grep '^HOTOPAY_RESULT: FAIL' "${LOG}" > /dev/null; then
    fail "테스트가 실패했습니다."
fi
grep '^HOTOPAY_RESULT: PASS' "${LOG}" > /dev/null || fail "테스트가 끝까지 실행되지 않았습니다 (종료 코드 ${RC}). 위 출력을 확인하세요."
[ "${RC}" -eq 0 ] || fail "테스트 러너가 종료 코드 ${RC} 로 끝났습니다."

echo
echo "✅ 모든 단계 통과"
