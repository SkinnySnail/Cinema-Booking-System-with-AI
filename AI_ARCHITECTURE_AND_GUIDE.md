# 🤖 Tài Liệu Chuyên Sâu Về Hệ Thống AI — Galaxy Cinema

> **Mục tiêu tài liệu:** Trình bày chi tiết kiến trúc, cơ chế hoạt động, quy trình huấn luyện/đóng gói `.joblib`, đánh giá thẳng thắn **điểm mạnh – điểm yếu**, và hướng dẫn **cấu hình – vận hành** tầng AI trong dự án **Galaxy Cinema**.

---

## 1. Triết Lý Thiết Kế & Kiến Trúc Tầng AI

Thay vì gọi API của các dịch vụ LLM bên ngoài (như OpenAI/Gemini), hệ thống AI của **Galaxy Cinema** được thiết kế theo mô hình **Internal Local ML Service** (chạy hoàn toàn cục bộ trên CPU hoặc kết hợp Ollama nội bộ):

```text
┌─────────────────────────┐
│  React 18 (Trình duyệt) │  ← KHÔNG giữ AI_SERVICE_KEY, KHÔNG biết URL của AI
└────────────┬────────────┘
             │ HTTP/JSON + Bearer JWT
             ▼
┌─────────────────────────┐
│  Backend PHP 8 (MVC)    │  ← Cầu nối duy nhất: AIClient.php & AIController.php
│  • Kiểm tra quyền RBAC  │  ← Truy vấn MySQL, khử PII trước khi đẩy sang Python
│  • Áp đặt luật nghiệp vụ│  ← Hậu kiểm độ tuổi, giờ giới nghiêm, tồn kho, quota
└────────────┬────────────┘
             │ HTTP nội bộ + Header X-AI-Key (so khớp hmac.compare_digest)
             ▼
┌─────────────────────────┐       ┌──────────────────────────────────────┐
│  AI Service (FastAPI)   │◄─────►│  ModelBundle (AI_MODEL_DIR)          │
│  • app.py (5 endpoint)  │       │  • manifest.json (SHA-256 + version) │
│  • engine.py            │       │  • *.joblib (đã qua Quality Gate)    │
│  • ollama_adapter.py    │       └──────────────────────────────────────┘
└────────────┬────────────┘
             │ HTTP localhost:11434 (tùy chọn nâng cao, timeout 9s)
             ▼
┌─────────────────────────┐
│  Ollama (Local Server)  │  ← qwen3-embedding:4b (Intent) & 0.6b (Sent/Rec)
└─────────────────────────┘
```

### 3 nguyên tắc kiến trúc cốt lõi
1. **Cô lập nội bộ (`Internal-Only`):** Dịch vụ Python (`ai-service/app.py`) không mở cổng ra ngoài Internet/trình duyệt và không kết nối trực tiếp vào MySQL. Mọi request vào `/recommendations`, `/chat`, `/sentiment`, `/forecast` đều bắt buộc có header `X-AI-Key` khớp HMAC với backend PHP.
2. **Bảo vệ dữ liệu cá nhân (`Zero PII`):** PHP chỉ gửi sang Python **ID số, thuộc tính phim, nội dung bình luận và số liệu tổng hợp**. Tuyệt đối không truyền tên khách hàng, email, số điện thoại, mật khẩu hay thông tin thanh toán.
3. **Hai chế độ chạy song song (Baseline & Tuned Hybrid) + Tự phục hồi:**
   - Khi **chưa cấu hình `AI_MODEL_DIR`**, dịch vụ dùng mô hình baseline nhẹ trong RAM (`scikit-learn`).
   - Khi **có `AI_MODEL_DIR`**, dịch vụ nạp các file `.joblib` đã huấn luyện (có thể kết hợp vector ngữ nghĩa từ Ollama). Nếu Ollama tắt hoặc quá hạn 9 giây, hệ thống tự động rơi về baseline mà không làm sập luồng bán vé.

---

## 2. Chi Tiết 4 Mô-đun AI Trong Dự Án

| # | Chức năng | Endpoint Python | Mô hình Baseline (Mặc định) | Mô hình Nâng cao (Tuned Bundle) | Đầu ra & Luật nghiệp vụ PHP kiểm soát |
|---|---|---|---|---|---|
| **1** | **Trợ lý điện ảnh (Chatbot)** | `POST /chat` | `TF-IDF char_wb (2-5)` + `LogisticRegression(C=12)` (9 intent) + Regex trích xuất thực thể | `qwen3-embedding:4b` + `LogisticRegression` (`intent.joblib`) + lớp xử lý ngữ cảnh & câu ghép | Phân loại 9 ý định (`greeting, recommend, showtimes, booking, cinemas, concessions, loyalty, payment, cancel`) + 2 lệnh (`sentiment`, `forecast`). PHP tự truy vấn suất chiếu thật trong MySQL, từ chối trực tiếp câu hỏi phim `T18` / `18+` đối với tài khoản dưới 18 tuổi, giữ ngữ cảnh TTL 15 phút. |
| **2** | **Gợi ý Phim & Combo** | `POST /recommendations` | Hybrid 3 tầng: `TF-IDF` (nội dung) + `Cosine/TruncatedSVD` (lọc cộng tác) + `Popularity` | `qwen3-embedding:0.6b` (cached LRU 1.000 phim) + trọng số & `svd_rank` đã tune (`recommendation.joblib`) | Chỉ trả phim có suất tương lai, bỏ phim loại `C` (cấm phổ biến), lọc phòng thủ 2 lớp PHP + Python (`exclude_t18`, `viewer_age < 18`) ẩn hoàn toàn phim `T18` với khán giả dưới 18 tuổi và kiểm tra độ tuổi theo ngày sinh; combo xếp theo lịch sử mua & kiểm tra tồn kho tại rạp. |
| **3** | **Phân tích Cảm xúc** | `POST /sentiment` | `TF-IDF (1-2)` + `LogisticRegression(C=5)` trên 72 mẫu bootstrap | `qwen3-embedding:0.6b` + `LogisticRegression` (`sentiment.joblib`) | Trả nhãn `positive / neutral / negative` + `confidence` + cờ `needs_review` (khi độ tin cậy `< threshold`). Tối đa 100 review/lần; Manager chỉ xem rạp mình quản lý; **không tự động xóa/ẩn review**. |
| **4** | **Dự báo Nhu cầu & Xếp lịch** | `POST /forecast` | `DictVectorizer` + `RandomForestRegressor(n_estimators=60, max_depth=8)` (nếu `< 20` suất dùng `smoothed_prior`) | `RandomForestRegressor` tune riêng cho từng rạp (`forecast-<cinema_id>.joblib`) | Dự báo tỷ lệ lấp đầy `sold / capacity` theo phim, thứ, khung giờ (`0, 3, 6...`). Chỉ sắp xếp lại thứ tự phim hợp lệ, giữ nguyên giờ đóng cửa & quota phim Việt `≥ 15%`. |

---

## 3. Quy Trình Huấn Luyện (`local-ai-tuning/`) & Cơ Chế `.joblib`

### 3.1. Pipeline huấn luyện offline 5 bước
Thư mục `local-ai-tuning/` tách rời khỏi runtime để huấn luyện, đánh giá và đóng gói mô hình trên CPU:
1. **Export dữ liệu (`export_database.php`):** Kết nối MySQL bằng giao dịch `READ ONLY`, ẩn danh hóa `user_id` bằng `TUNING_ANON_KEY`, xuất `forecast.csv`, `interactions.csv`, `movies.json`, `sentiment-unlabelled.csv`.
2. **Prepare (`tune.py prepare`):** Làm sạch, khử trùng lặp, chia tập `60% Train / 20% Validation / 20% Test`:
   - *Sentiment/Intent:* Dùng `StratifiedGroupKFold` theo `group_id` để các câu biến thể cùng gốc không lọt vào nhiều tập.
   - *Forecast/Recommendation:* Dùng `temporal_split` theo mốc thời gian (không xáo trộn tương lai vào quá khứ).
3. **Tune (`tune.py tune`):** Grid Search trên tập Train, chấm điểm trên Validation (giới hạn `≤ 36` tổ hợp để không treo CPU) và chọn ngưỡng tin cậy `threshold`.
4. **Evaluate (`tune.py evaluate`):** Chấm trên tập Test **đúng 1 lần** (`evaluation.json`), kiểm tra **Cổng chất lượng (Quality Gate)** trong `configs/default.json`:
   - Văn bản: `macro_f1 ≥ 0.70`, `review_precision ≥ 0.80`, `min_coverage ≥ 0.20`
   - Dự báo: `max_mae ≤ 0.25` và tốt hơn dự báo trung bình
   - Gợi ý: `ndcg_at_k ≥ 0.10` và vượt baseline phổ biến
5. **Bundle (`tune.py bundle` / `export_ollama_bundle.py`):** Đóng gói các mô hình đạt chuẩn thành thư mục bundle chứa các file `*.joblib` (nén `compress=3`) và `manifest.json`.

### 3.2. Kiểm định an toàn khi nạp `.joblib` (`ai-service/model_bundle.py`)
Vì `joblib.load()` sử dụng cơ chế pickle có khả năng thực thi mã nếu file bị giả mạo, `ModelBundle` thực hiện **4 lớp bảo vệ** khi khởi động:
1. Khớp chính xác `schema_version == 1` và `feature_contract == "cinema-ml-v1"`.
2. Khớp phiên bản chính xác của `scikit-learn` (`1.9.1`), `numpy` (`2.4.6`), `joblib` (`1.6.0`).
3. Kiểm tra đường dẫn không thoát ra ngoài thư mục bundle (chống Path Traversal) và dung lượng mỗi file `≤ 256 MB`.
4. Tính lại mã băm **SHA-256** của từng file `.joblib` và đối chiếu với `manifest.json` — lệch 1 byte sẽ từ chối khởi động.

---

## 4. Đánh Giá Thẳng Thắn: Điểm Mạnh & Điểm Yếu

### 4.1. Điểm mạnh (Strengths)
1. **Không bịa đặt dữ liệu nghiệp vụ (Zero Hallucination):** AI chỉ đóng vai trò hiểu câu hỏi hoặc chấm điểm ưu tiên; mọi suất chiếu, giá vé, tồn kho combo đều do PHP truy vấn trực tiếp từ MySQL.
2. **Xử lý tiếng Việt thực tế khá sắc bén ở tầng quy tắc (`engine.py`):**
   - Khử dấu an toàn với negative lookbehind để phân biệt *"lịch **chiếu**"* và *"buổi **chiều** mai"*.
   - Không nhầm tên phim **"MAI"** với từ chỉ thời gian *"tối mai"*.
   - Phân biệt thể loại *"phim **hài**"* với số lượng *"hai vé"*.
   - Hỗ trợ câu ghép đa ý định (vừa hỏi lịch chiếu vừa xin gợi ý), phủ định thể loại (*"không thích kinh dị"*), và ngữ cảnh *"cặp đôi / hẹn hò"*.
3. **Kỷ luật MLOps & Chống rò rỉ dữ liệu chuẩn mực:** Tách bạch Train/Val/Test theo nhóm và thời gian, có Quality Gate chặn mô hình kém, có `manifest.json` truy xuất nguồn gốc (*provenance tracking*).
4. **Chi phí bằng 0, riêng tư cao & chịu lỗi tốt:** Chạy hoàn toàn cục bộ, không tốn tiền API, không gửi PII ra ngoài, mất Ollama vẫn chạy tiếp nhờ cơ chế fallback.

### 4.2. Điểm yếu & Hạn chế (Weaknesses)
1. **Dữ liệu mặc định (Bootstrap Corpus) còn rất mỏng:**
   - `ai-service/data/sentiment.csv` chỉ có **72 câu tự soạn** (24 câu/lớp). Khi chạy kiểm chứng chéo 4-fold trong `ai-service/evaluate.py`, baseline chỉ đạt `Accuracy = 0.4583`, `Macro-F1 = 0.4473` — **chưa đủ độ chính xác cho vận hành thật** nếu chưa nạp bundle đã tune trên dữ liệu lớn.
   - Các kết quả thực nghiệm Ollama hiện tại dựa trên tập công khai (UIT-VSFC, PhoATIS, MASSIVE vi-VN, MovieLens, Kaggle Cinema) chứ chưa phải dữ liệu người dùng thực tế lâu dài của rạp.
2. **Chatbot chưa phải LLM hội thoại tự do:**
   - Chỉ nhận diện **9 intent cố định**; câu hỏi ngoài phạm vi sẽ rơi vào `unknown` hoặc trả link tra cứu chung.
   - **Chưa hỗ trợ khớp mờ (fuzzy matching)** cho tên phim/rạp bị gõ sai chính tả hoặc tiếng lóng/viết tắt nặng.
   - Câu trả lời được ghép theo mẫu cố định (template), chưa hỗ trợ hỏi *"rạp nào gần GPS của tôi nhất"* hoặc *"còn 2 ghế đôi hàng giữa không"*.
3. **Phân tích cảm xúc yếu với câu mỉa mai / đa khía cạnh:**
   - Do dùng `TF-IDF` hoặc `Frozen Embedding (0.6B) + LogisticRegression`, mô hình khó nhận ra bình luận châm biếm (*"Phim hay tới mức ngủ quên mất"*) hoặc vừa khen hình ảnh vừa chê kịch bản (cần fine-tune PhoBERT / ABSA để khắc phục).
4. **Giới hạn mở rộng của Hệ gợi ý & Dự báo:**
   - *Recommendation:* Chỉ học từ vé đã thanh toán (`Paid`), chưa ghi nhận hành vi click/xem trailer; ma trận tương tác cắt ở mức `1.000 users × 500 movies` để tính trực tuyến trên RAM.
   - *Forecast:* Chỉ dùng 4 đặc trưng (`movie_id, weekday, hour, weekend`), chưa có đặc trưng ngày lễ, thời tiết hay độ giảm nhiệt phim theo tuần; cần ít nhất **20–40 suất lịch sử** tại đúng `cinema_id` mới chạy được Random Forest.
5. **Chưa có Hot-Reload & Auto-Retrain:** Đổi `AI_MODEL_DIR` đòi hỏi khởi động lại container/tiến trình AI; việc train lại vẫn chạy thủ công qua CLI.

---

## 5. Hướng Dẫn Cấu Hình & Chạy Hệ Thống AI

### 5.1. Các biến môi trường cốt lõi

| Biến môi trường | Nơi đặt | Ý nghĩa & Giá trị mẫu |
|---|---|---|
| `AI_ENABLED` | Backend PHP | `"true"` để bật cầu nối AI, `"false"` để tắt hoàn toàn (lùi về fallback). |
| `AI_SERVICE_URL` | Backend PHP | URL nội bộ tới FastAPI (vd: `http://127.0.0.1:8001` khi chạy tay, `http://ai:8001` trong Docker). |
| `AI_SERVICE_KEY` | PHP **và** Python | Chuỗi hex bí mật dùng chung giữa PHP và Python (khớp header `X-AI-Key`). |
| `AI_MODEL_DIR` | Python AI Service | Đường dẫn thư mục chứa `manifest.json` và các file `.joblib`. Bỏ trống để chạy baseline. |
| `AI_OLLAMA_URL` | Python AI Service | Mặc định `http://127.0.0.1:11434` (trong Docker là `http://host.docker.internal:11434`). |

### 5.2. Cấu hình hành vi Chatbot trong Admin UI (`system_configs`)
Quản trị viên có thể chỉnh trực tiếp tại **Quản trị → Cấu hình hệ thống → Cấu Hình Chatbot**:
- `ai_chat_schedule_days` (mặc định `7`, cho phép `1–7`): Số ngày tra cứu lịch chiếu tối đa.
- `ai_chat_showtimes_per_day` (mặc định `8`, cho phép `1–20`): Số suất hiển thị tối đa mỗi ngày.
- `ai_chat_context_ttl_minutes` (mặc định `15`, cho phép `1–120`): Thời gian giữ ngữ cảnh hội thoại (phút).
- `ai_chat_empty_result_policy`: `suggest_alternatives` (gợi ý ngày/rạp gần nhất) hoặc `report_only`.
- `ai_chat_ambiguity_policy`: `clarify` (hỏi lại khi trùng nhiều phim/rạp) hoặc `first_match`.

### 5.3. Ba cách khởi chạy hệ thống có AI

#### Cách 1: Chạy nhanh 1-Click trên Windows (Khuyên dùng khi Demo)
Yêu cầu: Đã cài Docker Desktop, Ollama (`qwen3-embedding:4b`, `qwen3-embedding:0.6b`) và có thư mục bundle tại `local-ai-tuning/workspace/chatbot-bundle`.
```powershell
.\start-chatbot.ps1
# Hoặc thêm lịch chiếu mẫu đến cuối năm để demo:
.\start-chatbot.ps1 -SeedShowtimes
```
Script tự động kiểm tra SHA-256 các file `.joblib`, sinh `AI_SERVICE_KEY`, bật 4 container, làm nóng Ollama và mở trình duyệt tại `http://localhost:8081/?chat=1`.

#### Cách 2: Chạy bằng Docker Compose (Linux / Windows)
```bash
export AI_SERVICE_KEY=$(python3 -c "import secrets; print(secrets.token_hex(32))")
export CINEMA_AI_BUNDLE_DIR=./local-ai-tuning/workspace/chatbot-bundle
docker compose -f docker.yml -f docker-compose.ai.yml -f docker-compose.ollama.yml --profile ai up -d --build
```
*(Nếu chỉ chạy AI baseline không cần Ollama/bundle, bỏ `-f docker-compose.ollama.yml`.)*

#### Cách 3: Chạy thủ công cục bộ (Không dùng Docker, phù hợp debug code Python)
Yêu cầu Python 3.11 hoặc 3.12 (`ai-service/requirements.txt`: `fastapi==0.162.0`, `scikit-learn==1.9.1`, `numpy==2.4.6`, `joblib==1.6.0`).
```bash
# Terminal 1: Khởi động AI Service
cd ai-service
python3 -m venv .venv && .venv/bin/pip install -r requirements.txt
export AI_SERVICE_KEY="khoa_bi_mat_cua_ban"
# Tùy chọn nạp bundle: export AI_MODEL_DIR="/duong/dan/toi/bundle"
.venv/bin/uvicorn app:app --host 127.0.0.1 --port 8001

# Terminal 2: Khởi động Backend PHP (cùng AI_SERVICE_KEY)
export AI_ENABLED=true
export AI_SERVICE_URL=http://127.0.0.1:8001
export AI_SERVICE_KEY="khoa_bi_mat_cua_ban"
php -S localhost:8000 -t backend backend/index.php
```

### 5.4. Cách tự chạy Pipeline Train & Kiểm chứng mô hình đang hoạt động
```bash
# 1. Chạy thử toàn bộ pipeline tạo dữ liệu mẫu, tune, đánh giá & xuất bundle .joblib:
python3 local-ai-tuning/tune.py demo --out local-ai-tuning/workspace/demo-01
python3 local-ai-tuning/tune.py inspect local-ai-tuning/workspace/demo-01/bundle

# 2. Kiểm tra bộ test AI & PHP bridge (không cần DB thật):
python3 -m pytest -c local-ai-tuning/pytest.ini local-ai-tuning/tests ai-service/tests -q

# 3. Kiểm tra model đang nạp tại runtime:
curl http://127.0.0.1:8001/health
# Trả về: {"status":"ok","model_ready":true,"models":{"bundle_id":"...","tasks":[...]}}
```
Ngoài ra, trong JSON trả về của `POST /api/ai/chat`, các trường `intent_model` và `model` sẽ hiển thị chính xác hệ thống đang dùng `ollama/qwen3-embedding:4b+logistic-regression` hay đang ở chế độ dự phòng `tfidf-logistic-regression-fallback`.

