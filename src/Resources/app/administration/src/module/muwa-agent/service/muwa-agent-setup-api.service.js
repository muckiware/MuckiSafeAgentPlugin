const ApiService = Shopware.Classes.ApiService;

/**
 * Admin routes of the setup wizard ("Einrichtungen") and its templates. The
 * policy and template export routes answer with a file; those methods save it
 * through the browser and resolve with the file name.
 */
export default class MuwaAgentSetupApiService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = '_action/muwa/agent/setup') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'muwaAgentSetupApiService';
    }

    preview(payload) {
        return this.post(`${this.getApiBasePath()}/preview`, payload);
    }

    save(payload) {
        return this.post(this.getApiBasePath(), payload);
    }

    remove(id) {
        return this.httpClient
            .delete(`${this.getApiBasePath()}/${id}`, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    downloadPolicy(id) {
        return this.download(`${this.getApiBasePath()}/${id}/policy`, 'policy.yaml');
    }

    validateBlueprint(blueprint) {
        return this.post(`${this.getApiBasePath()}/blueprint/validate`, { blueprint });
    }

    saveTemplate(template) {
        return this.post(`${this.getApiBasePath()}/template`, template);
    }

    duplicateTemplate(id, technicalName, label) {
        return this.post(`${this.getApiBasePath()}/template/${id}/duplicate`, { technicalName, label });
    }

    removeTemplate(id) {
        return this.httpClient
            .delete(`${this.getApiBasePath()}/template/${id}`, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    exportTemplate(id) {
        return this.download(`${this.getApiBasePath()}/template/${id}/export`, 'template.json');
    }

    importTemplate(document) {
        return this.post(`${this.getApiBasePath()}/template/import`, document);
    }

    prepare(setupId, agentHostId) {
        return this.post(`${this.getApiBasePath()}/${setupId}/prepare`, { agentHostId });
    }

    prepareStatus(jobId) {
        return this.httpClient
            .get(`${this.getApiBasePath()}/prepare-job/${jobId}`, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    post(url, payload) {
        return this.httpClient
            .post(url, payload, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    download(url, fallbackName) {
        return this.httpClient
            .get(url, { headers: this.getBasicHeaders(), responseType: 'blob' })
            .then((response) => {
                const disposition = response.headers?.['content-disposition'] ?? '';
                const match = /filename="?([^";]+)"?/.exec(disposition);
                const fileName = match ? match[1] : fallbackName;

                this.saveBlob(response.data, fileName);

                return fileName;
            });
    }

    saveBlob(blob, fileName) {
        const objectUrl = URL.createObjectURL(blob);
        const link = document.createElement('a');

        link.href = objectUrl;
        link.download = fileName;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(objectUrl);
    }
}
