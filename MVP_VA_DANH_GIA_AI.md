# 🎬 Tổng Quan Dự Án, Phạm Vi MVP & Đánh Giá Thực Lực Hệ Thống AI

> **Dự án:** Galaxy Cinema — Hệ thống quản lý & đặt vé chuỗi rạp chiếu phim tích hợp AI cục bộ  
> **Stack công nghệ:** React 18 + TypeScript · PHP 8 (MVC thuần) · MySQL 8.0 · FastAPI + scikit-learn + Ollama (`Qwen3-Embedding`)

---

## 1. Tổng Quan Về Dự Án

### 1.1. Bài toán đặt ra
Một chuỗi rạp chiếu phim thực tế không chỉ dừng ở một trang web cho khách bấm mua ghế, mà là một **chuỗi vận hành khép kín đa tác nhân**:
- **Khách hàng (Guest / Member):** Cần tìm phim phù hợp sở thích, hỏi nhanh suất chiếu theo ngôn ngữ tự nhiên, giữ ghế không bị tranh chấp khi đang thanh toán, mua kèm bắp nước, áp khuyến mãi và nhận vé điện tử.
- **Nhân viên rạp (Staff):** Cần giao diện bán vé nhanh tại quầy (POS) cho khách vãng lai và công cụ quét mã QR tại cửa phòng chiếu chống dùng lại vé.
- **Quản lý chi nhánh (Manager):** Cần xếp lịch chiếu cho nhiều phòng mỗi ngày mà không trùng giờ, đủ thời gian dọn phòng, đạt chỉ tiêu tỷ lệ phim Việt, nắm bắt phản hồi khán giả và xem báo cáo doanh thu trong phạm vi rạp mình phụ trách.
- **Quản trị hệ thống (Admin):** Cần kiểm soát toàn bộ danh mục phim, hệ thống rạp, cấu hình tham số vận hành và phân quyền chi tiết có kiểm toán (audit).

**Galaxy Cinema** giải quyết trọn vẹn bài toán trên bằng kiến trúc **Web MVC kết hợp dịch vụ Học máy nội bộ (Internal Local AI)** — đưa 4 mô hình AI vào thẳng quy trình nghiệp vụ mà không phụ thuộc API trả phí bên ngoài.

### 1.2. Kiến trúc & Quy mô kỹ thuật

```text
[React 18 + TypeScript] ──(HTTP/JSON + JWT)──► [Backend PHP 8 MVC] ──(PDO ACID)──► [MySQL 8.0 (36 bảng)]
                                                       │
                                       (Internal HTTP + HMAC X-AI-Key)
                                                       ▼
                                       [AI Service: FastAPI + scikit-learn]
                                                       ↕
                                       [Local Ollama: qwen3-embedding 0.6B / 4B]
```

- **Cơ sở dữ liệu:** MySQL 8.0 với **36 bảng**, 44 khóa ngoại, hỗ trợ giao dịch ACID và cột JSON cho kiểm toán phân quyền.
- **Backend:** PHP 8 MVC tự xây dựng (~27.000 dòng code, **201 API routes**, 25 Controller nghiệp vụ + `BaseController`, 32 Model), tự kiểm soát Router, Middleware JWT, RBAC và cầu nối AI nội bộ (`backend/service/AIClient.php`).
- **Frontend:** React 18 + Vite + TypeScript (~60.000 dòng code), Tailwind CSS, shadcn/ui, React Query, Pusher (realtime), MapLibre (bản đồ rạp), ZXing (quét vé QR), Recharts (báo cáo).
- **Tầng AI:** Dịch vụ Python (`ai-service/`) tách biệt hoàn toàn với pipeline huấn luyện offline (`local-ai-tuning/`).

---

## 2. MVP (Minimum Viable Product) Của Dự Án

**MVP của Galaxy Cinema** được định nghĩa là tập hợp các luồng chức năng cốt lõi đủ để **vận hành trọn vẹn vòng đời một tấm vé xem phim và quản trị một chi nhánh rạp từ đầu đến cuối**, có tích hợp lớp hỗ trợ thông minh từ AI.

### 2.1. 4 Trụ cột trong phạm vi MVP (Đã hoàn thiện)

| Trụ cột MVP | Luồng chức năng cốt lõi | Cơ chế kỹ thuật đảm bảo tính khả dụng |
|---|---|---|
| **1. MVP Đặt vé & Thanh toán (Khách hàng)** | Tra cứu phim/rạp/lịch chiếu → Chọn ghế → Khóa ghế tạm 5–10 phút (`seat_holds`) → Chọn combo bắp nước & Voucher → Thanh toán (MoMo/VNPay/QR) → Sinh vé QR & tích điểm Loyalty. | `HoldSeatWorker.php` tự giải phóng ghế hết hạn; Transaction MySQL (`beginTransaction` / `rollBack`) chống tạo đơn lỗi hoặc bán trùng ghế; ẩn hoàn toàn phim `T18` với khách dưới 18 tuổi, chặn giờ giới nghiêm (`<13` trước 22:00, `<16` trước 23:00) và hoàn tồn kho bắp nước khi hủy/hoàn tiền. |
| **2. MVP Vận hành tại rạp (Staff & Manager)** | Bán vé trực tiếp tại quầy (POS) không cần tài khoản; quét vé QR tại cổng chuyển trạng thái `SOLD → USED`; quản lý tồn kho bắp nước theo từng rạp; sinh lịch chiếu tự động có xem trước (`dry_run`). | Chống quét trùng vé QR; thuật toán *Weighted Round-Robin* tự cộng 15 phút dọn phòng, đảm bảo hạn ngạch phim Việt `≥ 15%` và chặn phim nhãn `K` kết thúc sau 22:00 ở cả lịch tự động lẫn tạo/sửa thủ công. |
| **3. MVP Quản trị & Bảo mật (Admin)** | Xác thực JWT; phân quyền RBAC động 5 cấp (`Admin`, `Manager`, `Staff`, `Member`, `Guest`); cô lập dữ liệu Manager theo `cinema_staff`; thống kê doanh thu & tỷ lệ lấp đầy. | Gán quyền trực tiếp từ UI mà không sửa code; bắt buộc lý do (`reason`), lọc phạm vi `base_role`, bảo vệ vai trò hệ thống chỉ đọc và lưu vết `old_value` / `new_value` (`ROLE_PERMISSIONS_SYNC`) vào bảng `permission_audit_logs`; Rate Limiting `100 req/60s`. |
| **4. MVP AI Hỗ trợ Nghiệp vụ** | (1) Chatbot tiếng Việt tra cứu suất chiếu thật, (2) Gợi ý phim & combo cá nhân hóa, (3) Phân tích cảm xúc bình luận cho quản lý, (4) Dự báo tỷ lệ lấp đầy hỗ trợ xếp lịch. | Chạy 100% cục bộ trên CPU; không lộ thông tin cá nhân (Zero PII); có **cơ chế Fallback đa tầng** để toàn bộ luồng đặt vé vẫn sống ngay cả khi tắt AI Service. |

### 2.2. Những gì nằm ngoài MVP hiện tại (Post-MVP / Hướng mở rộng)
Để giữ phạm vi đồ án thực tế và kiểm soát được chất lượng, các hạng mục sau **chưa đưa vào MVP** hoặc mới dừng ở mức nền tảng:
- Ứng dụng di động gốc (Native iOS/Android) kèm thông báo đẩy (Push Notification).
- Đối soát tài chính tự động hai chiều (reconciliation batch) và hoàn tiền tự động qua cổng ngân hàng khi hủy vé.
- Gợi ý chọn **cặp ghế trống cạnh nhau / vị trí ghế đẹp nhất** trực tiếp ngay trong cửa sổ Chatbot.
- Hệ thống tự động huấn luyện lại mô hình theo lịch (Scheduled MLOps Pipeline + Model Registry tập trung) thay vì chạy CLI offline thủ công.

---

## 3. Đánh Giá Thẳng Thắn: AI Ở Đây Có Mạnh Không? Có Hạn Chế Gì?

### 3.1. Kết luận ngắn gọn (TL;DR)

> **Nếu xét về "sức mạnh trí tuệ thô" (Raw Model Intelligence):** AI của dự án ở mức **Cơ bản – Trung bình khá (Lightweight Classical ML + Frozen Embedding)**, **KHÔNG** mạnh về khả năng đối thoại mở, suy luận phức tạp hay hiểu ngữ cảnh sâu như các LLM lớn (GPT-4, Gemini, Claude) hoặc mô hình ngôn ngữ chuyên biệt tiếng Việt được fine-tune toàn phần (như PhoBERT).
>
> **Nhưng nếu xét về "Kỹ thuật tích hợp AI vào sản phẩm thật" (Applied ML Engineering, Bảo mật, Kiểm soát rủi ro & MLOps):** Phần AI này được thiết kế **RẤT MẠNH, CHẶT CHẼ VÀ THỰC TẾ** — vượt trội hơn hẳn cách làm phổ biến trong nhiều đồ án là chỉ gọi một API ChatGPT bên ngoài rồi hiển thị văn bản trả về.

---

### 3.2. Những điểm "Mạnh" thực sự của hệ thống AI này

1. **Không bịa đặt thông tin nghiệp vụ (Zero Hallucination cho lịch chiếu & phim):**
   - Trong bài toán bán vé, rủi ro lớn nhất của LLM sinh tự do là "bịa" ra giờ chiếu hoặc giá vé không có thật. Dự án giải quyết triệt để bằng cách chỉ dùng AI để **hiểu ý định & trích xuất thực thể** (`engine.py::understand`), còn toàn bộ kết quả lịch chiếu, phòng chiếu, điều kiện tuổi và tồn kho combo đều được `AIController.php` truy vấn bằng SQL chuẩn xác từ MySQL.
2. **Xử lý tinh tế nhiều bẫy ngôn ngữ tiếng Việt khi bỏ dấu:**
   - Code trong `ai-service/engine.py` giải quyết rất tốt các trường hợp dễ nhầm thực tế: phân biệt *"lịch **chiếu**"* với *"buổi **chiều** mai"* bằng negative lookbehind; không nhầm tên bộ phim **"MAI"** với từ chỉ ngày *"tối mai"*; phân biệt thể loại *"phim **hài**"* với số lượng *"mua **hai** vé"*; hiểu câu ghép đa ý định (vừa hỏi suất chiếu tại rạp cụ thể, vừa lọc thể loại yêu thích, loại trừ thể loại ghét và ưu tiên cặp đôi hẹn hò).
3. **Kỷ luật huấn luyện học máy & Chống rò rỉ dữ liệu chuẩn mực (`local-ai-tuning/`):**
   - Chia dữ liệu văn bản bằng `StratifiedGroupKFold` theo `group_id` (đảm bảo các câu biến thể cùng gốc không lọt đồng thời vào cả Train và Test).
   - Chia dữ liệu dự báo và gợi ý theo **thứ tự thời gian nghiêm ngặt** (`temporal_split` 60/20/20), đóng băng lịch sử Train khi đánh giá Test.
   - Áp dụng **Cổng chất lượng (Quality Gate)** (`Macro-F1 ≥ 0.70`, `MAE ≤ 0.25`, `NDCG@6 ≥ 0.10`) và khóa file `evaluation.json` chỉ cho phép chấm tập Test đúng 1 lần.
4. **Cơ chế đóng gói & kiểm định file `.joblib` an toàn 4 lớp (`model_bundle.py`):**
   - Khóa cứng phiên bản `scikit-learn`, `NumPy`, `joblib` và `feature_contract`; kiểm tra toàn vẹn mã băm **SHA-256** trước khi gọi `joblib.load()`; chặn tấn công leo thang đường dẫn (`path traversal`) và giới hạn dung lượng `≤ 256MB`.
5. **Kiến trúc Hybrid linh hoạt + Tự phục hồi (Graceful Fallback):**
   - Hỗ trợ nâng cấp chất lượng hiểu văn bản bằng vector ngữ nghĩa từ **Ollama `qwen3-embedding:4b` và `0.6b`** chạy cục bộ, có kiểm tra khớp mã `digest` của mô hình.
   - Khi máy không bật Ollama hoặc phản hồi quá 9 giây, dịch vụ lập tức bắt ngoại lệ `OllamaUnavailable` và rơi về mô hình `TF-IDF` / `smoothed_prior` / `popularity` trong RAM mà không gây lỗi giao diện.
6. **Tôn trọng quyền quyết định của con người & quy tắc kinh doanh (Human-in-the-Loop):**
   - AI không tự xóa/ẩn bình luận tiêu cực (chỉ gắn cờ `needs_review` khi độ tin cậy thấp), không tự tạo đơn thu tiền, và khi xếp lịch chỉ sắp xếp lại thứ tự phim hợp lệ chứ không vi phạm giờ đóng cửa hay quota phim Việt.

---

### 3.3. Những hạn chế thực tế của AI trong dự án (Cần nắm rõ)

Dưới đây là các giới hạn kỹ thuật được xác thực trực tiếp từ mã nguồn và dữ liệu trong repo:

#### 1. Dữ liệu huấn luyện mặc định (Bootstrap Corpus) còn rất nhỏ
- **Thực trạng trong repo:** File `ai-service/data/sentiment.csv` đi kèm dịch vụ mặc định chỉ có **72 câu tự biên soạn** (24 câu `positive`, 24 `neutral`, 24 `negative`), và bộ mẫu intent cơ sở trong `engine.py` gồm **~58 câu mẫu** cho 9 nhãn.
- **Hệ quả:** Khi chạy đánh giá chéo 4-fold trên tập 72 câu mặc định này (`ai-service/evaluate.py`), mô hình baseline chỉ đạt `Accuracy ≈ 0.4583` và `Macro-F1 ≈ 0.4473` — chỉ đủ chứng minh luồng kỹ thuật hoạt động, **chưa đủ độ chính xác cho kiểm duyệt thực tế nếu chưa nạp bundle đã tune**.
- Ngay cả khi dùng bản tune mở rộng trong `local-ai-tuning/ollama_experiment.py` (kết hợp UIT-VSFC, PhoATIS, MASSIVE vi-VN, MovieLens, Kaggle Cinema), đây vẫn là **dữ liệu công khai / khác miền**, chưa phải dữ liệu hành vi thật tích lũy dài hạn của chính khách hàng tại rạp.

#### 2. Chatbot là bộ phân loại Intent + Luật Regex, chưa phải AI hội thoại tự do
- **Giới hạn ý định:** Chatbot chỉ phân loại vào **9 nhóm ý định cố định** (`greeting`, `recommend`, `showtimes`, `booking`, `cinemas`, `concessions`, `loyalty`, `payment`, `cancel`) cùng 2 lệnh tra cứu cảm xúc/dự báo. Các câu hỏi ngoài phạm vi sẽ rơi vào `unknown`.
- **Nhạy cảm với lỗi chính tả & từ lóng:** Nhận diện tên phim và tên rạp hiện dựa trên chuẩn hóa bỏ dấu và so khớp chuỗi con/từ khóa (`re`), **chưa có cơ chế khớp mờ (fuzzy matching / Levenshtein)** khi khách gõ sai chính tả (*"rạp nguyễn duu"*, *"phim maii"*) hoặc viết tắt kiểu mạng xã hội (*"tối nay có phim j hay ko shop"*).
- **Chưa giải quyết câu hỏi không gian & sơ đồ ghế chi tiết:** Chatbot chưa trả lời được *"rạp nào gần vị trí GPS của tôi nhất"* hay *"suất 19:30 còn 2 ghế đôi ở hàng giữa không"*, và câu trả lời được lắp ghép từ mẫu câu cố định (template) chứ không diễn đạt linh hoạt như LLM sinh văn bản.

#### 3. Phân tích cảm xúc chưa bắt tốt câu mỉa mai hoặc đa sắc thái
- Phương pháp `TF-IDF` hoặc `Frozen Embedding (0.6B) + Logistic Regression` phân loại trên toàn bộ bình luận thành 1 nhãn duy nhất.
- Mô hình sẽ lúng túng trước các bình luận **châm biếm/mỉa mai** (*"Phim hay tới mức ngủ ngon từ đầu tới cuối"*) hoặc **khen – chê đan xen theo khía cạnh** (*"Âm thanh IMAX cực đỉnh nhưng kịch bản rời rạc, giá bắp nước hơi đắt"*) — bài toán này cần fine-tune mô hình Transformer tiếng Việt như **PhoBERT** hoặc phân tích cảm xúc theo khía cạnh (ABSA).

#### 4. Hệ gợi ý mới học từ giao dịch đã thanh toán & giới hạn kích thước ma trận
- **Thiếu tín hiệu hành vi ngầm (Implicit Feedback):** Chỉ ghi nhận các vé ở trạng thái đã thanh toán (`Paid`), chưa học từ hành vi xem trang chi tiết phim, bấm xem trailer, tìm kiếm hay bỏ giỏ hàng.
- **Giới hạn quy mô tính toán trực tuyến:** Để chạy nhanh trên CPU trong mỗi request, `engine.py::recommend` giới hạn danh mục tối đa `500` phim, `10.000` dòng tương tác gần nhất và xây ma trận đặc `1.000 users × 500 movies` rồi chạy `TruncatedSVD` trực tiếp. Cách này chạy rất mượt cho quy mô MVP, nhưng nếu hệ thống tăng lên hàng trăm nghìn người dùng thực tế sẽ cần chuyển sang tính toán trước (precompute) hoặc dùng Vector Database.
- **Gợi ý Combo đơn giản:** Xếp hạng bắp nước mới dựa trên số lần từng mua (`affinity`) và độ phổ biến chung (`popularity`), chưa khai phá luật kết hợp giỏ hàng chuyên sâu (ví dụ phim hành động suất tối thường mua kèm combo cỡ lớn).

#### 5. Dự báo nhu cầu còn ít đặc trưng ngoại sinh & cần dữ liệu lịch sử theo từng rạp
- **Đặc trưng đơn giản:** `RandomForestRegressor` hiện chỉ dùng 4 đặc trưng (`movie_id`, `weekday`, `hour` gom bậc 3 giờ, `weekend`). Mô hình chưa biết đến các yếu tố tác động mạnh đến doanh thu phòng vé như **ngày lễ/Tết, chương trình giảm giá vé, thời tiết mưa bão, hay độ giảm nhiệt của phim sau tuần công chiếu đầu tiên**.
- **Bài toán Cold-start cho rạp mới / phim mới:** Cần ít nhất **20–40 suất chiếu lịch sử** tại đúng `cinema_id` đó để mô hình rừng ngẫu nhiên hoạt động hiệu quả; dưới ngưỡng này hệ thống phải lùi về trung bình làm mượt (`smoothed_prior`).

---

### 3.4. Bảng Tổng Hợp Nhanh (Dùng Khi Trả Lời Phản Biện Đồ Án)

| Khía cạnh đánh giá | Mức độ | Điểm mạnh để nhấn mạnh | Hạn chế cần thừa nhận thẳng thắn |
|---|---|---|---|
| **Độ tin cậy nghiệp vụ** | ⭐⭐⭐⭐⭐ | Không bịa lịch chiếu; kiểm soát bằng SQL thật & ràng buộc tuổi/quota. | Câu trả lời theo mẫu (template), kém uyển chuyển hơn LLM. |
| **Kiến trúc & Bảo mật AI** | ⭐⭐⭐⭐⭐ | Nội bộ qua HMAC, Zero PII, khóa version & kiểm tra SHA-256 cho `.joblib`. | Phải khởi động lại dịch vụ khi đổi `AI_MODEL_DIR` (chưa hot-reload). |
| **Quy trình MLOps / Tuning** | ⭐⭐⭐⭐☆ | Có chia tập chống rò rỉ dữ liệu, Cổng chất lượng, khóa chấm Test 1 lần. | Chạy CLI thủ công offline, chưa tự động hóa định kỳ (cron/Airflow). |
| **Độ thông minh mô hình** | ⭐⭐⭐☆☆ | Nhẹ, chạy mượt trên CPU không cần GPU, nâng cấp được bằng Ollama 4B/0.6B. | Yếu trước lỗi chính tả nặng, tiếng lóng, câu mỉa mai và phim/rạp mới tinh. |
| **Chất lượng dữ liệu hiện có** | ⭐⭐☆☆☆ | Có sẵn công cụ `export_database.php` chỉ đọc & ẩn danh để thu thập dữ liệu thật. | Tập seed mặc định rất nhỏ (72 câu sentiment); bản tune hiện dựa vào tập công khai. |

> 💡 **Gợi ý trả lời nếu Hội đồng hỏi *"Tại sao không gọi API ChatGPT/Gemini cho thông minh hơn?"*:**  
> *"Nhóm chủ đích chọn kiến trúc ML cục bộ + Frozen Embedding thay vì gọi LLM thương mại vì 3 lý do kỹ thuật: (1) **Bảo mật & Chi phí** — dữ liệu khách hàng và doanh thu rạp không rời khỏi máy chủ nội bộ, chi phí vận hành bằng 0 và chạy được trên CPU; (2) **Kiểm soát nghiệp vụ tuyệt đối** — tránh hoàn toàn hiện tượng LLM tự bịa suất chiếu hoặc giá vé sai lệch; và (3) **Tính chủ động học thuật** — nhóm tự xây dựng trọn vẹn quy trình từ chuẩn hóa dữ liệu chống rò rỉ, dò tham số, kiểm định cổng chất lượng đến đóng gói và xác thực an toàn file `.joblib`."*

