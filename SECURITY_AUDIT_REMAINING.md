# hotopay 보안 점검 현황

드라이버 분리(1단계)와 서비스 분리(2단계) 리팩토링, 코드 리뷰(3~4단계), 템플릿과 운영 환경 보강(5~6단계)에서 수정한 문제와, 아직 남아 있는 항목을 정리한 문서입니다.
경로는 모두 `modules/hotopay/` 기준입니다.

- 심각도: C(치명적), H(높음), M(중간). L1~L3은 특정 결제수단을 사용할 때 드러나는 잠재 취약점이며, Low는 위험도가 낮은 항목입니다.
- 검증 범위: 임시 MariaDB와 PG 스텁으로 확인했습니다. 실제 PG 또는 샌드박스 결제와 브라우저 화면은 확인하지 않았습니다.

## 1. 수정 완료된 취약점

| ID | 심각도 | 수정 위치 | 변경 내용 |
| --- | --- | --- | --- |
| C1 | 치명적 | `hotopay.controller.php` `triggerAfterInsertDocument()`, `_buildProductVars()`<br>`hotopay.admin.controller.php` `procHotopayAdminInsertProduct()`, `procHotopayAdminModifyProduct()` | 글을 쓰면서 다른 상품의 번호나 옵션 번호를 보내 가격과 옵션을 바꿀 수 있던 문제. 필요한 값만 복사하고, 상품 저장에 실패하면 옵션을 추가하지 않으며, 다른 상품의 옵션은 거부합니다. |
| C2 | 치명적 | `drivers/IamportDriver.php`, `services/PaymentService.php` | 아임포트 결제를 서버에서 조회하여 주문번호, 금액, 통화, `imp_uid` 재사용을 확인합니다. |
| C3 | 치명적 | `services/PurchaseStateService.php`, `services/PaymentService.php` | 실패/취소 요청을 반복하여 포인트와 재고를 여러 번 돌려받을 수 있던 문제. 상태를 실제로 변경한 요청만 반환 처리를 합니다. |
| H1 | 높음 | `services/PurchaseStateService.php` `activatePurchase()`, `services/PaymentService.php` | 상품은 항상 주문한 회원에게 지급합니다. 실패/취소, 포인트, 무통장, 토스 정기결제는 주문한 회원의 로그인이 필요합니다. |
| H2 | 높음 | `services/PurchaseStateService.php`, `services/PaymentService.php` `_completeDeposit()` | 만료, 취소, 환불된 주문은 다시 완료되지 않습니다. 뒤늦게 입금되면 409로 응답하고 관리자에게 알립니다. |
| H4 | 높음 | `tpl/purchase_data.html`, `services/OrderService.php` `_resolvePayMethod()` | 관리자 결제 데이터 화면의 모든 출력을 이스케이프하고, 임의의 `pay_method` 문자열을 저장할 수 없게 했습니다. |
| H6 | 높음 | `hotopay.controller.php` `triggerAfterUpdateDocument()`, `hotopay.admin.controller.php` `procHotopayAdminModifyProduct()` | 요청의 상품 번호 대신 글에 연결된 상품만 수정하며, 소유자 또는 관리자인지 확인합니다. 해당 상품에 첨부된 이미지만 삭제합니다. |
| H7 | 높음 | `lib/Toss/Toss.php`, `lib/KakaoPay/KakaoPay.php`, `lib/Paypal/Paypal.php`, `lib/Iamport/Iamport.php`, `hotopay.class.php` `githubUpdateCheck()` | PG API와 GitHub 업데이트 확인 통신에 `CURLOPT_SSL_VERIFYPEER = true`, `CURLOPT_SSL_VERIFYHOST = 2`와 타임아웃을 적용합니다. |
| H8 | 높음 | `hotopay.model.php` `getProducts()`, `updateExpiredPurchaseStatus()` | 상품 조회 중에 주문 만료 처리가 실행되지 않습니다. 만료는 주문별로 잠근 뒤 한 번만 처리합니다. |
| H9 | 높음 | `services/OrderService.php` `_deductPoint()` | 포인트 행을 잠그고 잔액을 확인한 뒤 차감하여, 동시에 주문해도 보유 포인트를 초과할 수 없습니다. |
| H10 | 높음 | `services/PurchaseStateService.php` `activatePurchase()` | 완료 처리가 중복 호출되어도 그룹, 적립 포인트, 알림이 한 번만 처리됩니다. |
| H11 | 높음 | `services/OrderService.php`, `services/PaymentService.php`, `hotopay.cron.php` | 관리자가 켠 결제수단만 허용하고, 정기결제 상품은 정기결제를 지원하는 PG로만 결제합니다. 주문한 PG와 다른 승인 경로를 거부하며, 크론이 겹쳐 실행되어도 한 번만 청구합니다. |
| M1 | 중간 | `hotopay.admin.controller.php` `_insertProductImage()` | 실제로 업로드된 파일인지와 파일 내용의 MIME을 확인합니다. 관리자가 아니면 사이트의 첨부파일 제한을 적용합니다. |
| M3 | 중간 | `services/PurchaseStateService.php` `cancelPurchase()`, `hotopay.admin.controller.php` `procHotopayAdminPurchaseStatusChange()`, `lib/Toss/Toss.php` | 환불 금액과 주문 상태를 확인하고, 처리 결과를 관리자에게 그대로 알립니다. 토스 환불은 한 건이라도 실패하면 실패로 처리합니다. |
| M4 | 중간 | `lib/Toss/Toss.php`, `lib/Iamport/Iamport.php`, `lib/Paypal/Paypal.php`, `drivers/TossDriver.php` | `paymentKey`, `imp_uid`, PayPal 주문 ID의 형식을 확인하고 `rawurlencode()`를 적용합니다. 토스 승인 응답의 `orderId`, `totalAmount`, 통화를 주문과 대조합니다. |
| M5 | 중간 | `services/OrderService.php`, `hotopay.model.php` `minusOptionStock()`, `rollbackOptionStock()` | 저장하기 전에 모든 값을 검증하고, 같은 옵션을 여러 줄로 주문해도 합계로 재고를 확인합니다. 재고는 주문 수량만큼 차감하고 되돌립니다. |
| M6 | 중간 | `drivers/TossBillingDriver.php` | 청구 전에 모든 정기결제 항목을 검증하고, 일부만 결제되면 이미 청구한 항목을 취소합니다. |
| M7, L3 | 중간 / 잠재 | `drivers/TossDriver.php`, `drivers/PayPalDriver.php`, `hotopay.model.php` `changeCurrency()` | 토스 웹훅은 `paymentKey`로 다시 조회하여 확인합니다. 0, 음수, 무한대 환율은 사용하지 않습니다. |
| M9 | 중간 | `drivers/PaypleDriver.php`, `services/PaymentService.php` `_refundPayple()` | 페이플 환불 웹훅은 주문 행을 잠그고, 검증한 뒤 주문이 바뀌지 않았는지 다시 확인합니다. |
| H3 | 높음 | `conf/module.xml`, `tpl/purchase_list.html`, `tpl/product_list.html` | 주문 상태 변경과 상품 삭제를 POST로만 허용합니다. 링크를 POST 폼으로 바꾸어 CSRF 검사를 받습니다. |
| H5, M8 | 높음 / 중간 | `skins/default/`, `tpl/` | 템플릿에 `autoescape`를 적용하고, 인라인 스크립트에는 `JSON_HEX_*` 옵션을 사용한 `json_encode()`로 값을 전달합니다. |
| M2 | 중간 | `hotopay.model.php` `encryptKey()`, `decryptKey()`, `hotopay.admin.controller.php`, `hotopay.class.php`, `scripts/reencryptBillingKeys.php`, 관리자 빌링키 화면 | 빌링키를 libsodium(`sodium:`)으로 암호화하며, 변조된 값은 거부합니다. 암호화 키는 `crypto.encryption_key`에서 만듭니다. 관리자 화면에서는 키를 가리고, 직접 입력한 키도 암호화하여 저장합니다. 기존 평문 키는 스크립트로 다시 암호화할 수 있습니다. |
| L1 | 잠재 | `drivers/IamportDriver.php` | 아임포트 웹훅의 상태 값을 믿지 않고 서버에서 조회한 결과만 사용합니다. |
| L2 | 잠재 | `drivers/PayPalDriver.php`, `lib/Paypal/Paypal.php` | 페이팔 캡처의 상태, 금액, 통화, 주문번호를 확인합니다. |
| Low | 낮음 | `hotopay.admin.view.php` `dispHotopayAdminPurchaseList()` | 회원 검색 결과가 없을 때 전체 주문이 표시되지 않습니다. |
| Low | 낮음 | `services/NotificationService.php` `adminMailer()` | 관리자 메일에 들어가는 회원 이름과 상품명을 이스케이프합니다. |
| Low | 낮음 | `tpl/pg_config.html` | PG 비밀 키를 화면에 표시하지 않으며, 빈 값으로 저장하면 기존 값을 유지합니다. |
| Low | 낮음 | `hotopay.class.php` `_getCallbackBaseUrl()`, `lib/KakaoPay/KakaoPay.php`, `lib/Paypal/Paypal.php` | 콜백 URL을 요청의 `HTTP_HOST` 대신 사이트 기본 도메인(`Context::getDefaultUrl()`)으로 만듭니다. |
| Low | 낮음 | `lib/HotopayLicenseValidator.php`, `lib/autoload.php` | `eval`로 실행하던 라이선스 검증 클래스를 일반 PHP 파일로 분리했습니다. 검증 결과는 이전과 같습니다. |
| Low | 낮음 | `hotopay.model.php` `changeMessageRegisterKey()`, `services/NotificationService.php` `messageMailer()` | 구매자 메일 본문에 들어가는 상품명 등을 이스케이프합니다. SMS와 쪽지는 그대로 전송합니다. |
| - | - | `lib/Iamport`, `lib/Paypal`, `lib/Currency` | 접속 토큰을 로그에 남기지 않고, 환율 API 통신에도 TLS 검증과 타임아웃을 적용합니다. |

### 코드 리뷰에서 발견하여 수정한 문제

아래 문제는 위 표의 ID와 별개로, 리팩토링 이후 코드 리뷰에서 발견했습니다.

| 문제 | 수정 위치 | 변경 내용 |
| --- | --- | --- |
| 상품 주문 화면에서 바로 결제할 수 없음 | `services/OrderService.php` `_buildItems()` | 주문 화면은 수량을 보내지 않으므로, 수량 항목이 없으면 1로 처리합니다. 빈 값, 0, 음수, 숫자가 아닌 값은 계속 거부합니다. |
| 입금 기한 전에 주문이 만료됨 | `hotopay.model.php` `updateExpiredPurchaseStatus()`, `services/PurchaseStateService.php` `expirePurchase()` | 입금 대기 주문은 PG의 입금 기한(토스 `virtualAccount.dueDate`, 아임포트 `vbank_date`)이 지나야 만료됩니다. 기한이 없으면 주문 후 72시간과 결제 만료 시간 설정 중 긴 쪽을 사용합니다. 결제 대기 주문은 기존 설정을 그대로 사용합니다. |
| 중첩 트랜잭션에서 예외가 발생하면 이후 저장 내용이 사라짐 | `services/PurchaseStateService.php` `runInTransaction()`, `rollbackToLevel()`, `hotopay.model.php` `copyPurchaseExtraInfo()` | 시작할 때의 트랜잭션 단계까지 모두 되돌립니다. 교착 상태 등으로 DB가 먼저 되돌린 경우도 실패로 처리합니다. |
| 결제되었지만 주문과 일치하지 않는 건을 알리지 않음 | `drivers/`의 토스, 카카오페이, 아임포트, 페이팔, 페이플 드라이버, `services/PaymentService.php` | 금액, 통화, 주문번호가 다르거나 페이팔이 매입을 보류하면 관리자에게 알립니다. |
| 승인 결과를 알 수 없을 때 결제 실패로 처리함 | `drivers/KakaoPayDriver.php`, `drivers/PaypleDriver.php`, `lib/Payple/Payple.php`, `services/PaymentService.php` | 타임아웃, 5xx, 읽을 수 없는 응답이면 주문을 결제 대기로 유지하고 관리자에게 알립니다. 구매자가 새로고침하거나 취소해도 실패로 바뀌지 않습니다. 토스와 페이팔도 결제 조회까지 실패하면 관리자에게 알립니다. |
| 아임포트 결제에서 관리자 알림이 전송되지 않음 | `drivers/IamportDriver.php` `_isUsedByOtherPurchase()` | 조회 결과를 닫지 않아 쪽지를 저장하지 못하던 문제를 수정했습니다. |
| `REFUNDING` 주문을 복구할 수 없음 | `services/PurchaseStateService.php` `cancelPurchase()`, `drivers/TossDriver.php`, `drivers/PaypleDriver.php`, `lib/Toss/Toss.php` | 관리자가 환불을 다시 시도할 수 있고, 토스와 페이플의 환불 웹훅으로도 완료됩니다. 토스에서 이미 취소된 결제는 환불 성공으로 처리합니다. |
| 지급/회수 중 DB 오류를 무시함 | `services/PurchaseStateService.php` `_fulfill()`, `refundPurchase()` | 그룹, 포인트, 영수증, 구독 처리에 실패하면 전체를 되돌립니다. 다른 모듈의 트리거가 그룹이나 포인트 변경을 막은 경우도 실패로 처리합니다. |
| 같은 DB 서버를 쓰는 사이트끼리 잠금이 겹침 | `services/PurchaseStateService.php` `buildLockName()`, `hotopay.cron.php` | 잠금 이름에 DB 이름과 테이블 접두사의 해시를 포함합니다. |

### DB 스키마와 운영 환경 보강

| 항목 | 수정 위치 | 변경 내용 |
| --- | --- | --- |
| DB 버전 9 | `schemas/hotopay_purchase.xml`, `hotopay.class.php` `_migratePurchaseTable()` | `pay_data`를 `text`로 바꾸고, 결제한 PG를 저장하는 `pay_pg` 컬럼을 추가하여 기존 주문도 채웁니다. `iamport_uid`는 빈 값을 NULL로 바꾸고 유니크 인덱스를 추가하여, 같은 `imp_uid`가 동시에 들어와도 한 주문만 완료됩니다. 여러 번 실행해도 안전합니다. |
| 승인 결과를 알 수 없는 주문의 만료 | `hotopay.model.php` `updateExpiredPurchaseStatus()`, `services/PurchaseStateService.php` `expirePurchase()`, `tpl/purchase_list.html` | `approval_unknown` 주문은 자동으로 만료되지 않습니다. 관리자는 PG에서 확인한 뒤 주문 목록에서 결제를 확정하거나 "미결제 확인 후 취소"를 선택합니다. |
| 정기결제 중복 청구 | `hotopay.cron.php`, `lib/Toss/Toss.php`, `lib/Payple/Payple.php`, `services/PurchaseStateService.php` `formatRenewalOrderId()` | 구독 번호와 결제 예정일로 만든 고정 주문번호(`HTR{구독 번호}D{예정일}`)로 청구합니다. 토스는 응답을 받지 못하면 이 번호로 실제 결제 여부를 조회합니다. 환불과 웹훅에도 같은 번호를 사용합니다. |
| 정기결제 결과를 알 수 없는 경우 | `hotopay.cron.php` `holdSubscription()` | 타임아웃, 5xx, 읽을 수 없는 응답이면 구독을 `PENDING_RENEW`로 보류하고 관리자에게 알립니다. 구매자의 그룹은 유지하며 다시 청구하지 않습니다. 결제한 뒤 저장에 실패한 경우도 관리자에게 알립니다. |
| 크론이 관리자 설정을 덮어씀 | `hotopay.class.php` `_getFreshConfig()`, `hotopay.cron.php` `_saveCronConfigFields()`, `hotopay.model.php` `updateCurrency()` | 저장하기 직전에 DB의 최신 설정을 다시 읽고 실행 시각 등 필요한 값만 바꿉니다. 설정을 읽지 못하면 저장하지 않습니다. |
| 크론 중단 | `hotopay.cron.php` `renewSubscriptionWithLock()` | 교착 상태로 DB가 트랜잭션을 먼저 되돌려도 나머지 구독을 계속 처리합니다. |

## 2. 남아 있는 항목

### 배포할 때 할 일

1. 배포하기 전에 `hotopay.cron.php` 크론을 중지합니다. 모듈 업데이트가 끝날 때까지 다시 실행하지 않습니다.
   - 크론을 중지하지 못한 경우를 대비하여, DB 버전이 9보다 낮거나 `pay_pg` 컬럼이 없으면 정기결제를 청구하지 않고 로그만 남깁니다. 건너뛴 구독은 업데이트 후 다음 크론에서 갱신됩니다.
2. DB를 백업하고, 배포 직후 관리자 화면에서 모듈 업데이트를 실행합니다. 실행하기 전에는 `pay_pg` 컬럼이 없어 새 주문을 저장할 수 없습니다. 업데이트가 끝나면 크론을 다시 시작합니다.
3. 기존 사이트는 저장된 설정이 유지되므로 빌링키 암호화 수단이 `none`일 수 있습니다. 설정에서 libsodium을 선택한 뒤 아래 명령을 실행합니다.

   ```bash
   php index.php hotopay.reencryptBillingKeys --dry-run
   php index.php hotopay.reencryptBillingKeys
   ```

4. `files/config/config.php`의 `crypto.encryption_key`를 별도로 백업합니다. 이 값을 잃어버리거나 바꾸면 암호화된 빌링키를 복구할 수 없습니다.
5. PHP 오류 로그에 `unique_iamport_uid was not created`가 있으면 중복된 `iamport_uid`를 정리하고 인덱스를 직접 추가합니다. 중복이 있으면 인덱스 생성만 건너뜁니다.

### 배포 후 달라지는 화면

XSS를 막기 위해 아래 내용에 포함된 HTML은 더 이상 적용되지 않고 글자 그대로 표시됩니다. HTML을 사용하고 있었다면 일반 텍스트로 바꿔야 합니다.

- 상품 주문 화면(`skins/default/order_page.html`)의 상품 설명
- 주문 완료 화면(`skins/default/order_success.html`)의 무통장 입금 계좌 안내. 줄바꿈은 그대로 적용됩니다.

### 외부 요인으로 남은 취약점

| 위치 | 문제 | 조치 |
| --- | --- | --- |
| `skins/default/pay_process.html` | 저장된 페이플 빌링키로 결제하면 `PCD_PAYER_ID`가 세션과 HTML에 노출됩니다. 페이플 결제창 SDK가 브라우저에서 이 값을 요구합니다. | 페이플의 서버 간 결제 방식을 사용할 수 있는지 확인하고, 가능하면 전환합니다. |
| `modules/board/skins/aplos_v2/` | 이 모듈 밖의 스킨이라 이스케이프 여부를 확인하지 않았습니다. | 상품명과 옵션명을 출력하는 부분을 확인합니다. |
| `tpl/js/jquery-ui.min.js` | jQuery UI 1.12.1을 사용합니다. 이후 버전에서 XSS 취약점이 수정되었습니다. | 1.13.2 이상으로 교체하고 관리자 화면을 확인합니다. |
| `lib/Currency/driver/Exchangeratehost.php` | API 키를 URL로 전달합니다. | 제공사가 지원하면 헤더로 전달하고, 키를 주기적으로 교체합니다. |

### 운영 시 주의 사항

- 카카오페이와 페이플은 결제 조회 API를 연동하지 않아, 승인 결과를 알 수 없으면 관리자가 PG에서 직접 확인해야 합니다. 조회 API로 자동 대사하는 기능을 추가하는 것을 권장합니다.
- `PENDING_RENEW` 구독은 PG에서 알림에 적힌 주문번호를 확인한 뒤 처리합니다.
  - 결제되었다면 다음 결제 예정일을 변경하고 상태를 `ACTIVE`로 바꿉니다.
  - 결제되지 않았다면 상태만 `ACTIVE`로 바꿉니다. 다음 크론에서 같은 주문번호로 다시 청구합니다.
  - 페이플이 같은 주문번호의 중복 결제를 거부하는지는 확인하지 못했습니다. 반드시 결제 여부를 먼저 확인해야 합니다.
- 토스 최초 정기결제는 항목마다 새로운 주문번호로 청구하므로, 상태 변경 웹훅을 주문과 연결할 수 없습니다. 항목별 주문번호를 저장해야 합니다.
- PG에서 승인되었지만 상품 지급에 실패한 주문은 결제 대기로 남아 다른 주문처럼 만료됩니다. 관리자 알림을 받으면 만료되기 전에 처리해야 합니다.
- `REFUNDING`으로 남은 주문은 주문 목록에서 환불을 다시 시도할 수 있습니다. 부분 환불은 같은 금액이 한 번 더 환불될 수 있으므로 먼저 PG에서 환불 여부를 확인합니다. 페이플은 이미 환불된 결제에 오류를 반환할 수 있으며, 이 경우 환불 웹훅으로 완료됩니다.
- 재고를 1개만 차감하던 이전 버전의 주문을 환불하면 주문 수량만큼 재고가 돌아옵니다. 여러 개를 주문한 기존 주문은 재고를 확인합니다.
- 관리자 알림은 차단되지 않은 최고관리자 중 번호가 가장 작은 회원에게 전송됩니다. 다른 회원이 받게 하려면 모듈 설정에 `admin_member_srl`을 저장합니다. (관리자 화면에는 입력란이 없습니다)

### 확인하지 못한 항목

실제 PG와 브라우저가 필요한 항목입니다. 배포 전에 샌드박스에서 확인합니다.

- [ ] PG별 결제, 취소, 부분 환불, 웹훅 (토스, 카카오페이, 페이팔, 페이플, 아임포트)
- [ ] 카카오페이와 페이팔 결제 후 사이트 기본 도메인으로 돌아오는지
- [ ] 토스와 페이플 정기결제 갱신에서 `HTR...` 주문번호를 받는지, 같은 번호로 다시 요청하면 거부하는지
- [ ] 토스 정기결제용 시크릿 키로 주문번호 조회 API를 호출할 수 있는지
- [ ] 관리자 화면의 주문 상태 변경, 상품 삭제, 빌링키와 구독 수정, PG 설정 저장
- [ ] 데스크톱과 모바일에서 주문, 장바구니, 결제 화면
