const problems = (subject) => ({
    401: 'You are signed out. Sign in again and retry.',
    403: `This ${subject} can’t be changed right now.`,
    404: `This ${subject} can’t be found any more.`,
    413: 'This file is larger than the server accepts.',
    419: 'This page is too old. Reload it and retry.',
    429: 'Too many files at once. Wait a minute and retry.',
});

/**
 * @param subject What the file is for, to name in a problem.
 */
export const send = (url, file, subject, onProgress = () => {}) =>
    new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        request.open('PUT', `${url}?${new URLSearchParams({ name: file.name })}`);
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('Content-Type', 'application/octet-stream');
        request.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]').content);
        request.upload.onprogress = ({ loaded, total }) => onProgress(Math.floor((loaded / total) * 100));
        request.onload = () => {
            if (request.status === 201) {
                resolve();
            } else if (request.status === 422) {
                reject(new Error(JSON.parse(request.responseText).message));
            } else {
                reject(new Error(problems(subject)[request.status] ?? 'Something went wrong. Try again.'));
            }
        };
        request.onerror = () => reject(new Error('The connection was lost. Try again.'));
        request.send(file);
    });
