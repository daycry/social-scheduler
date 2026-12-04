// Same UUID syntax as Illuminate\Support\Str::isUuid.
export function isPublicId(value) {
    return typeof value === 'string' && /^[a-f\d]{8}(?:-[a-f\d]{4}){3}-[a-f\d]{12}(?![\s\S])/i.test(value);
}
