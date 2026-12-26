# HotoPay 테스트

별도 도구 없이 PHP CLI(7.4 이상)만 있으면 됩니다. 라이믹스 루트에서 실행합니다.

```bash
php modules/hotopay/tests/run.php               # 전체
php modules/hotopay/tests/run.php Unit          # 단위 테스트만
php modules/hotopay/tests/run.php Integration   # 통합 테스트만
php modules/hotopay/tests/run.php Concurrency   # 파일 이름으로 고르기
```

종료 코드가 0이고 마지막 줄이 `HOTOPAY_RESULT: PASS`여야 성공입니다.

> **운영 DB에서 실행하지 마세요.** 테스트는 자기가 만든 데이터만 지우지만, 실행하는 동안 실제 테이블에
> 회원·상품·주문을 만들고 주문 만료 처리와 정기결제 크론을 실행합니다. 모듈을 업데이트하지 않은 사이트에서는
> DB 마이그레이션도 실행됩니다. 빈 라이믹스나 개발 사이트에서만 실행하세요.

## 테스트 목록

| 파일 | 확인하는 것 |
|---|---|
| `Unit/HarnessTest` | 러너, 목 서버, 워커 프로세스가 실패를 놓치지 않는가 |
| `Unit/DriverRegistryTest` | 결제수단마다 올바른 PG 드라이버를 고르는가 |
| `Unit/CryptoAndLicenseTest` | 빌링키 암호화와 변조 감지, 라이선스 서명 검증 |
| `Unit/CurrencyAndModelTest` | 환율 계산, 알림 문구의 이스케이프, 상태와 결제수단 이름 |
| `Unit/PgDriversUnitTest` | PG 드라이버 8종의 승인 검증, 응답 유실, 위조된 웹훅 |
| `Integration/OrderFlowTest` | 수량·금액·세금 계산, 재고와 포인트 차감, 실패한 주문의 반환, 빌링키 소유권 |
| `Integration/PaymentAndWebhookTest` | 결제창에서 돌아온 요청과 웹훅이 주문에 반영되는 과정, 다른 PG를 이용한 공격, 결과를 알 수 없는 결제 |
| `Integration/PgOrderIdTest` | 새 주문은 UUID로, 이전 주문은 HT 번호로 결제·취소·환불·웹훅이 처리되는가 |
| `Integration/StateMachineAndRefundTest` | 모든 상태 변경 조합, 지급과 회수를 한 번만 하는가, 만료 시각, 환불 재시도, 트랜잭션 롤백 |
| `Integration/ConcurrencyTest` | 프로세스 6~8개가 동시에 요청해도 중복 지급이나 초과 판매가 없는가 |
| `Integration/NotificationTest` | 관리자 알림을 실제 최고관리자 또는 설정한 회원에게 보내는가 |
| `Integration/CronAndMigrationTest` | 정기결제를 한 번만 청구하는가, 실행 시각을 저장하면서 관리자가 바꾼 설정을 유지하는가, DB v8 → v9 마이그레이션, 빌링키 재암호화 스크립트 |
| `Integration/SecurityAndAdminTest` | 판매자의 상품 탈취, 이미지 업로드, 액션의 CSRF 설정, 비밀 키 보존, 화면의 XSS |
| `Integration/HttpPgClientTest` | PG 클라이언트가 보내는 실제 HTTP 요청과 오류 응답 처리 |

## CI

`tests/ci.sh`가 정적 검사(PHP 문법, XML, 템플릿 컴파일)와 전체 테스트를 한 번에 실행합니다. push와 pull request마다
`.github/workflows/test.yml`이 PHP 7.4, 8.0, 8.2, 8.4, 8.5와 MySQL 8.0에서 캐시를 끈 상태와 memcached를 켠 상태로 각각 실행합니다.

라이믹스가 설치되어 있지 않으면 `HP_DB_*`의 DB에 자동으로 설치합니다. 이미 설치된 사이트에서는 `HP_DB_*`를 무시하고
그 사이트의 DB를 사용합니다.

```bash
git clone --depth 1 https://github.com/rhymix/rhymix.git
cp -r hotopay rhymix/modules/hotopay && cd rhymix
HP_DB_NAME=rhymix_test HP_DB_PASS=비밀번호 bash modules/hotopay/tests/ci.sh
```

| 환경변수 | 기본값 | 설명 |
|---|---|---|
| `HP_DB_HOST` / `HP_DB_PORT` | `127.0.0.1` / `3306` | 자동 설치에 사용할 DB 서버 |
| `HP_DB_USER` / `HP_DB_PASS` | `root` / 없음 | DB 계정 |
| `HP_DB_NAME` / `HP_DB_PREFIX` | `rhymix_test` / `rx_` | 비어 있는 DB의 이름과 테이블 접두사 |
| `HP_CACHE` | 사이트 설정 | `off` 또는 `memcached`. 이 프로세스에서만 바뀝니다. |
| `HP_ORDER_ID` | 없음 | `uuid`이면 테스트용 주문을 UUID 주문번호로 만듭니다. 기본값은 이전 버전에서 만든 HT 주문입니다. |
| `HP_CACHE_SERVER` | `memcached://127.0.0.1:11211` | `HP_CACHE=memcached`일 때 접속할 서버. 접속할 수 없으면 실패합니다. |

PHP 확장 `pdo_mysql`, `mbstring`, `simplexml`, `json`, `curl`, `sodium`, `gd`, `openssl`이 필요합니다. 크론은 root로 실행할 수
없으므로 root가 아닌 계정으로 실행해야 합니다.

## 알아둘 점

- PG 서버에는 접속하지 않습니다. 모든 HTTPS 요청을 로컬 목 서버로 보내며, 등록하지 않은 요청이 있으면 테스트가 실패합니다.
  목 서버의 인증서를 신뢰하게 하려고 `run.php`는 PHP 프로세스를 한 번 다시 시작합니다.
- 응답 시간 초과는 연결을 끊는 방식(`drop`)으로 재현합니다. PG 클라이언트에는 두 경우가 똑같이 "응답 없음"으로 보입니다.
- 모듈 설정은 메모리에서만 바꾸고 DB에 저장하지 않습니다. 메일과 문자도 보내지 않습니다.
- 모듈 코드에서 발생한 PHP 경고는 실패로 셉니다. 동작에 영향이 없는 기존 경고는 이유와 함께 `Runner::KNOWN_WARNINGS`에
  적어 두었고, 실행할 때마다 목록을 출력합니다. PHP 사용 중단 알림은 예외 없이 실패입니다.
- 단언을 한 번도 실행하지 않은 테스트와 60초 안에 끝나지 않는 워커는 실패로 처리합니다.
- 끝날 때 남은 데이터가 있는지 테이블마다 확인하고, 있으면 실패로 처리합니다.
- 결제나 입금을 기다리는 실제 주문이 있는 사이트에서는 시작하지 않고 실패합니다. 주문을 만드는 테스트가 기한이 지난 주문을
  모두 만료시키기 때문입니다.
- 갱신일이 지난 실제 구독이 있는 사이트에서는 크론 테스트를 건너뜁니다. CI에서는 건너뛴 테스트도 실패입니다.
