<?php

namespace Ryra\Core\Messenger\Serialization;

/**
 * Đánh dấu message đi qua hàng đợi dưới dạng JSON thay vì PHP serialize, để service viết bằng ngôn ngữ khác (Node, Go...)
 * đọc / gửi được. Định dạng: {"class": "<FQCN>", "properties": {...}}; content_type của message AMQP = application/json.
 *
 * Chỉ class có đánh dấu này mới được dựng lại từ JSON (chặn việc đẩy class tuỳ ý vào hàng đợi). Thuộc tính phải là dữ liệu
 * thuần (chuỗi, số, bool, null, mảng) - dựng lại qua constructor theo tên tham số.
 */
interface JsonMessage
{
}
