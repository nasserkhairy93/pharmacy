"""Domain errors. The API layer maps them to HTTP status codes."""


class DomainError(Exception):
    status = 400
    code = "domain_error"

    def __init__(self, message: str):
        super().__init__(message)
        self.message = message


class NotFound(DomainError):
    status = 404
    code = "not_found"


class Conflict(DomainError):
    status = 409
    code = "conflict"


class InsufficientStock(DomainError):
    status = 409
    code = "insufficient_stock"


class ValidationFailed(DomainError):
    status = 422
    code = "validation_failed"


class AuthFailed(DomainError):
    status = 401
    code = "auth_failed"


class Forbidden(DomainError):
    status = 403
    code = "forbidden"
