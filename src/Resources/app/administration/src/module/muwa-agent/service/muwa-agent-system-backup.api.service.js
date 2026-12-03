const ApiService = Shopware.Classes.ApiService;

/**
 * Admin routes of the host system backup ("Systemsicherung"). Passwords are
 * sent to the server once and never kept, logged or echoed by this service.
 */
export default class MuwaAgentSystemBackupApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = '_action/muwa/agent/system-backup') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'muwaAgentSystemBackupApiService';
    }

    state() {
        return this.httpClient
            .get(this.getApiBasePath(), { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    setup(payload) {
        return this.httpClient
            .post(`${this.getApiBasePath()}/setup`, payload, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    toggle(enabled) {
        return this.httpClient
            .post(`${this.getApiBasePath()}/toggle`, { enabled }, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    probe() {
        return this.httpClient
            .post(`${this.getApiBasePath()}/probe`, {}, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    reapply(id) {
        return this.httpClient
            .post(`${this.getApiBasePath()}/${id}/reapply`, {}, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    release(id) {
        return this.httpClient
            .delete(`${this.getApiBasePath()}/${id}`, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }
}
