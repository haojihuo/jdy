declare namespace Api {
  /**
   * namespace Auth
   *
   * backend: POST /api/v1/auth/companies | /api/v1/auth/login
   */
  namespace Auth {
    interface LoginToken {
      token: string;
      refreshToken: string;
    }

    interface UserInfo {
      userId: string;
      userName: string;
      /** 当前企业员工姓名。空表示本次 /auth/me 没有可用姓名。 */
      displayName: string | null;
      companyId: number | null;
      mobile: string | null;
      companyName: string | null;
      identity: string | null;
      isOwner: boolean | null;
      mustChangePassword: boolean;
    }
  }
}
