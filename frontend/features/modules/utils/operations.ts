import type { ApiUser } from "../../../lib/api.ts";
import type { ApiModule, Row } from "../api-types.ts";

export function permittedOperations(config: ApiModule, row: Row, user: ApiUser) {
  return (config.operations?.(row, user) ?? [])
    .filter(operation => !operation.permission || user.permissions.includes(operation.permission));
}
