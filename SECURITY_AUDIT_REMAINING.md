# hotopay 보안 점검 현황

드라이버 분리(1단계)와 서비스 분리(2단계) 리팩토링, 이후 코드 리뷰(3단계)에서 수정한 문제와, 아직 남아 있는 취약점을 정리한 문서입니다.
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
| L1 | 잠재 | `drivers/IamportDriver.php` | 아임포트 웹훅의 상태 값을 믿지 않고 서버에서 조회한 결과만 사용합니다. |
| L2 | 잠재 | `drivers/PayPalDriver.php`, `lib/Paypal/Paypal.php` | 페이팔 캡처의 상태, 금액, 통화, 주문번호를 확인합니다. |
| Low | 낮음 | `hotopay.admin.view.php` `dispHotopayAdminPurchaseList()` | 회원 검색 결과가 없을 때 전체 주문이 표시되지 않습니다. |
| Low | 낮음 | `services/NotificationService.php` `adminMailer()` | 관리자 메일에 들어가는 회원 이름과 상품명을 이스케이프합니다. |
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

## 2. 남아 있는 취약점과 조치 방법

아래 항목은 다음 이유로 이번 작업에서 수정하지 않았습니다.

- JS/CSS와 인라인 스크립트가 들어 있는 템플릿은 별도 승인 없이 수정할 수 없습니다.
- 템플릿 전체에 이스케이프를 적용하면 의도적으로 HTML을 출력하는 부분까지 화면에서 확인해야 합니다.
- DB 스키마와 암호화 키를 바꾸려면 운영 데이터 이전이 필요합니다.

### H3. 관리자 GET 액션 CSRF (높음)

- 위치: `conf/module.xml:25-26`, `tpl/purchase_list.html:53`, `tpl/product_list.html:35`
- 문제: `procHotopayAdminPurchaseStatusChange`와 `procHotopayAdminDeleteProduct`가 GET을 허용합니다. 관리자가 조작된 링크를 누르기만 해도 주문이 완료되거나 상품이 삭제될 수 있습니다.
- 참고: 세션 쿠키가 `SameSite=Lax`이므로 다른 사이트에 있는 `<img>` 요청에는 쿠키가 전송되지 않습니다. 그러나 외부 링크 클릭 같은 최상위 GET 탐색과, 게시글에 넣은 이미지처럼 같은 사이트 안에서 발생하는 요청에는 쿠키가 전송되므로 공격할 수 있습니다.
- 조치:
  1. 두 템플릿의 링크를 CSRF 토큰이 포함된 POST 폼으로 바꿉니다.
  2. 그 후 `conf/module.xml`에서 두 액션의 `method="GET|POST"`를 제거합니다. 순서가 바뀌면 관리자 버튼이 동작하지 않습니다.

### H5, M8. 템플릿 XSS (높음 / 중간)

- 위치: `skins/default/`의 `order_page.html`, `cart.html`, `cart_checkout.html`, `order_list.html`, `order_failed.html`, `order_success.html`, `pay_process.html`과 `tpl/`의 `product_list.html`, `modify_product.html`, `index_cartlist.html`, `index_subscription.html` 등
- 문제: 상품명, 옵션명, 회원 정보, 요청 값을 이스케이프하지 않고 출력합니다. 인라인 스크립트의 문자열에도 그대로 들어갑니다. 결제 실패 화면의 `code`와 `message`는 PHP에서 걸러지지만, 나머지 값은 그대로입니다.
- 조치:
  1. 각 템플릿에 `<config autoescape="on">`을 추가하고, HTML 출력이 필요한 변수에만 `|noescape`를 사용합니다.
  2. 인라인 스크립트에는 `{json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)|noescape}` 형태로 값을 전달합니다.
  3. `modules/board/skins/aplos_v2/`처럼 별도로 만든 스킨도 함께 확인합니다.

### M2. 빌링키 보호 (중간)

- 위치: `hotopay.class.php:127`, `hotopay.model.php` `encryptKey()`, `decryptKey()`, `skins/default/pay_process.html:146`, 관리자 빌링키 화면
- 문제: 빌링키 암호화의 기본값이 `none`이라 DB에 평문으로 저장됩니다. 저장된 페이플 빌링키로 결제하면 `PCD_PAYER_ID`가 세션과 HTML에 노출됩니다. 관리자 화면에서도 빌링키가 가려지지 않습니다.
- 이번에 줄인 범위: 토스 빌링키는 더 이상 복호화하여 세션에 저장하지 않습니다.
- 조치:
  1. libsodium 또는 KMS를 기본 암호화 방식으로 사용하고, 키는 DB 밖에 보관합니다.
  2. 기존 빌링키를 다시 암호화하는 스크립트를 만듭니다. 평문과 암호문이 섞인 기간에도 읽을 수 있도록 접두사로 구분합니다.
  3. 페이플의 서버 간 결제 방식을 사용할 수 있는지 확인하고, 가능하면 빌링키를 브라우저로 보내지 않습니다.
  4. 관리자 화면에서는 마지막 몇 자리만 표시합니다.

### Low / Info

| 위치 | 문제 | 조치 |
| --- | --- | --- |
| `tpl/pg_config.html` | PG 비밀 키를 `type="text"`로 그대로 표시 | `type="password"`로 바꾸고, 저장된 값은 표시하지 않으며, 빈 값으로 저장하면 기존 값 유지 |
| `lib/KakaoPay/KakaoPay.php:15`, `lib/Paypal/Paypal.php:92` | 콜백 URL을 `HTTP_HOST`로 생성 | 사이트 설정의 기본 도메인(`Context::getDefaultUrl()`) 사용 |
| `tpl/js/jquery-ui.min.js` | jQuery UI 1.12.1. 이후 버전에서 XSS 취약점이 수정됨 | 1.13.2 이상으로 교체하고 관리자 화면 확인 |
| `hotopay.class.php` 마지막 줄 | `HotopayLicenseValidator`가 압축된 코드를 `eval`로 실행함. 정적으로 복호화하여 확인한 결과 공개키로 라이선스를 검증하는 클래스이며 백도어 징후는 없음. 다만 이 형태로는 코드 변경을 검토하거나 변조를 알아채기 어려움 | 평문 PHP 파일로 분리 |
| `services/NotificationService.php` `messageMailer()` | 구매자 메일의 상품명은 이스케이프하지 않음. 같은 치환 함수를 SMS에서도 사용함 | `changeMessageRegisterKey()`에 HTML 여부를 구분하는 인자 추가 |

### DB 스키마 권장 사항

- `hotopay_purchase.iamport_uid`: 빈 값을 NULL로 바꾼 뒤 유니크 인덱스를 추가합니다. 현재는 조회로만 재사용을 확인하므로, 같은 `imp_uid`가 동시에 들어오는 경우를 DB에서 막지 못합니다.
- `hotopay_purchase.pay_data`: `varchar(5000)`이라 PG 응답이 길면 저장에 실패합니다. 이 경우 상품은 지급되고 관리자에게 알림이 가지만, 자동으로 환불할 수 없습니다. `text`로 바꾸는 것을 권장합니다.
- 결제한 PG를 저장하는 `pay_pg` 컬럼이 없어 `pay_method`로 구분합니다. 컬럼을 추가하고 기존 주문을 채우는 것을 권장합니다.
- 토스 정기결제를 처리하는 동안 구독이 `PENDING` 상태로 저장됩니다. 관리자 구독 화면에 이 상태를 추가해야 합니다.

### 운영 권장 사항

- 카카오페이와 페이플은 승인 결과를 알 수 없으면 주문을 결제 대기로 유지하고 관리자에게 알립니다. 결제 만료 시간(기본 1시간)이 지나면 다른 주문처럼 만료되어 재고와 포인트가 반환되므로, 그 전에 PG에서 확인하고 결제를 확정하거나 환불해야 합니다. 결제 조회 API로 자동 대사하는 기능을 추가하는 것을 권장합니다.
- PG에서 승인되었지만 상품 지급에 실패한 주문도 결제 대기로 남아 같은 방식으로 만료됩니다. 관리자 알림을 받으면 만료되기 전에 처리해야 합니다.
- 정기결제 갱신(`hotopay.cron.php`)은 응답이 타임아웃되면 실제로 청구되었더라도 갱신 실패로 처리하며, 알림을 보내지 않습니다. 결제 주기별로 고정된 주문번호나 멱등키를 사용해야 합니다.
- 토스 최초 정기결제는 항목마다 새로운 주문번호로 청구하므로, 상태 변경 웹훅을 주문과 연결할 수 없습니다. 항목별 주문번호를 저장해야 합니다.
- `lib/Currency/driver/Exchangeratehost.php`의 API 키는 URL 대신 헤더로 전달하고(제공사가 지원하는 경우), 주기적으로 교체합니다.
- 관리자에게 "확인이 필요한 결제가 있습니다" 쪽지가 오면 PG 관리자 화면에서 실제 결제 여부를 확인해야 합니다. 쪽지는 크론 알림과 같이 회원 번호 4번으로 전송됩니다.
- `REFUNDING` 상태로 남은 주문은 PG 환불 이후의 회수 처리에 실패했거나, PG와 통신하는 도중 PHP가 중단된 주문입니다. 후자는 PG에서 환불되지 않았을 수 있습니다.
  - 관리자는 `procHotopayAdminPurchaseStatusChange`에 `status=CANCEL`로 다시 요청하여 환불을 재개할 수 있습니다. 단, `tpl/purchase_list.html:54`의 환불 버튼은 아직 `DONE`과 `APPROVED`에서만 표시됩니다. 인라인 스크립트가 있는 템플릿이라 수정하지 않았으므로, 승인을 받아 `REFUNDING`을 조건에 추가해야 합니다.
  - 부분 환불을 재개할 때는 먼저 PG에서 환불 여부를 확인해야 합니다. 이전 요청이 이미 처리되었다면 같은 금액이 한 번 더 환불될 수 있습니다.
  - 페이플은 이미 환불된 결제를 다시 환불하면 오류가 반환되어 `REFUNDING`으로 남을 수 있습니다. 이 경우 페이플의 환불 웹훅으로 완료됩니다.
- 배포 전에 생성된 주문은 옵션별로 재고를 1개만 차감했지만, 배포 후 취소하거나 환불하면 주문 수량만큼 재고가 돌아옵니다. 여러 개를 주문한 기존 주문을 환불할 때는 재고를 확인해야 합니다.
