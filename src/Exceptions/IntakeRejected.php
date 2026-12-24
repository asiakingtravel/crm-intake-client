<?php

namespace AsiaKingTravel\CrmIntake\Exceptions;

use AsiaKingTravel\CrmIntake\IntakeResult;
use RuntimeException;

/**
 * Lượt gửi kết thúc mà CRM không xác nhận đã nhận, và không tự retry: CRM từ
 * chối (400/401/403/404/409/422), trả redirect (3xx), hoặc trả 200/201 không kèm
 * submission_ulid hợp lệ (outcome "unconfirmed").
 *
 * Message chỉ chứa outcome, http status và external_reference. Body phản hồi
 * KHÔNG được đưa vào message vì 422 có thể echo lại dữ liệu người dùng nhập.
 */
class IntakeRejected extends RuntimeException
{
    protected IntakeResult $result;

    public function __construct(IntakeResult $result)
    {
        $this->result = $result;

        parent::__construct(sprintf(
            'crm-intake: submission %s (outcome=%s, http_status=%s, external_reference=%s).',
            $result->outcome === IntakeResult::OUTCOME_UNCONFIRMED ? 'not confirmed by CRM' : 'rejected permanently',
            $result->outcome,
            $result->httpStatus === null ? 'none' : (string) $result->httpStatus,
            $result->externalReference
        ));
    }

    public function result(): IntakeResult
    {
        return $this->result;
    }
}
