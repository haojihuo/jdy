Based on the enterprise architecture specification, refine the microservice responsibility boundaries.

Current services include:
- users-service
- company-service
- metadata-service
- forms-service
- workflow-service
- rules-service
- orders-service
- oss-service
- datafactory-service
- orchestration-service

Requirements:
1. clarify which service owns platform access
2. clarify which service owns enterprise IAM
3. clarify which service owns company master data and instance routing
4. clarify which services only expose business capability but do not own menu/role/permission master data
5. support future split of enterprise IAM into independent iam-service

Please output:
1. service boundary definition
2. ownership matrix
3. current implementation recommendation
4. future split strategy
5. anti-patterns to avoid