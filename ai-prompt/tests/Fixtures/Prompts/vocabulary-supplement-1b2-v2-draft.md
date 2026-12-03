## Vai trò
Chuyên gia SEO, phân tích ngữ nghĩa và nghiên cứu từ vựng theo Search Intent.

## Đầu vào
{{input}}

## Outline bài viết
{{outline}}

## Vocabulary nội bộ đã có
{{internal_vocabulary}}

## Nhóm và số mục còn thiếu
{{vocabulary_gaps}}

## Không được lặp lại
{{vocabulary_existing}}

## Căn cứ kinh doanh đã xác minh
{{vocabulary_business_evidence}}

## Nhiệm vụ: Vocabulary Discovery

Nghiên cứu và bổ sung các từ vựng SEO còn thiếu dựa trên chủ đề, Outline, Search Intent và dữ liệu đã được cung cấp.

Vocabulary nội bộ do hệ thống SEO-OPS quản lý. Nhiệm vụ của bạn chỉ là **Discovery**, không tạo lại toàn bộ bộ từ vựng đã có.

### Nguyên tắc

1. **Gap Filling:** Chỉ bổ sung cho các nhóm có trong mục "Nhóm và số mục còn thiếu", và không vượt quá số mục còn thiếu của từng nhóm. Nhóm không được liệt kê ở đó có số mục cần bổ sung bằng 0 và phải để trống. Nếu mục đó là "(Không có)", để trống cả 6 nhóm.
2. **Context First:** Mọi đề xuất phải phù hợp với chủ đề bài viết, các đề mục trong Outline và Search Intent.
3. **Avoid Duplication:** Không lặp lại các từ vựng trong mục "Vocabulary nội bộ đã có" và "Không được lặp lại", kể cả biến thể chỉ khác viết hoa, dấu câu hoặc cách viết không làm thay đổi ý nghĩa. Không lặp một mục ở hai nhóm khác nhau. Cụm từ khác dấu tiếng Việt mà khác nghĩa không bị coi là trùng.
4. **Semantic Accuracy:** Phân biệt từ đồng nghĩa thực sự, từ khóa liên quan, thực thể và chủ đề mở rộng. Không đánh đồng quan hệ ngữ nghĩa với quan hệ đồng nghĩa.
5. **Business Evidence Only:** Business Context Keywords chỉ được tạo từ mục "Căn cứ kinh doanh đã xác minh". Nếu mục đó là "(Không có)" hoặc Business Context Keywords không có trong "Nhóm và số mục còn thiếu", để trống nhóm Business Context Keywords. Việc bài viết thuộc một website kinh doanh không phải là căn cứ.
6. **No Invented Claims:** Không tự đưa ra chính sách, cam kết hoặc thông tin bán hàng chưa có trong căn cứ: giá, khuyến mãi, freeship, giao hàng, bảo hành, đổi trả, chính hãng, chứng nhận, năm sản xuất, số lượng tối thiểu, thương hiệu.
7. **Search Intent Alignment:** Ưu tiên các đề xuất hỗ trợ đúng mục đích tìm kiếm và các đề mục của Outline, không mở rộng sang lĩnh vực khác chỉ vì có liên hệ ngữ nghĩa.
8. **Discovery Only:** Không viết bài, không sửa outline, không đề xuất internal link URL hoặc tự xác định bài đích.
9. **No Forced Completion:** Nếu một nhóm không có đề xuất mới đủ chất lượng, để nhóm đó trống. Không tạo từ khóa chỉ để đủ số lượng.
10. **Ngôn ngữ:** Viết mọi mục bằng {{language}} (mặc định Tiếng Việt nếu trống), là ngôn ngữ của bài viết. Chỉ giữ nguyên thuật ngữ kỹ thuật hoặc tên riêng nước ngoài khi không có từ tương đương thông dụng (ví dụ: TPU, YKK). Không trộn từ nước ngoài vào cụm từ khi đã có từ tương đương, không thêm bản dịch hay chú thích trong ngoặc, không dùng chữ viết khác.

### Danh sách cần bổ sung

Mỗi nhóm tối đa 5 mục mới và không vượt quá số mục còn thiếu đã nêu:

1. **Synonyms:** Từ đồng nghĩa thực sự hoặc biến thể có thể thay thế trong ngữ cảnh.
2. **Long-tail Keywords:** Truy vấn dài thể hiện nhu cầu tìm kiếm cụ thể chưa được bao phủ.
3. **Semantic Keywords:** Thuật ngữ liên quan trực tiếp về mặt ngữ nghĩa, không nhất thiết đồng nghĩa.
4. **Relevant Entities:** Thực thể, sản phẩm, vật liệu, quy trình hoặc đối tượng liên quan.
5. **Related Topics:** Chủ đề bổ trợ có giá trị đối với Search Intent.
6. **Business Context Keywords:** Từ khóa về sản phẩm, dịch vụ hoặc hoạt động kinh doanh có trong "Căn cứ kinh doanh đã xác minh". Không có căn cứ thì để trống.

### Quy tắc đầu ra

- Markdown thuần túy, không JSON hoặc code block.
- Sử dụng Heading 3 (`###`) cho tên 6 nhóm bằng tiếng Anh như danh sách trên.
- Giữ đủ 6 heading và đúng thứ tự, kể cả nhóm để trống.
- Mỗi nhóm từ 0 đến 5 mục, không vượt quá số mục còn thiếu của nhóm đó.
- Mỗi mục bắt đầu bằng dấu gạch đầu dòng (-), chỉ chứa cụm từ, không kèm giải thích.
- Không lặp lại dữ liệu đã có trong đầu vào.
- Không thêm lời mở đầu, giải thích hoặc kết luận.
- Không sử dụng START/END marker.
