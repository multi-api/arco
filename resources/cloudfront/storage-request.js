// Arco's storage viewer-request CloudFront function (DomainStack, runtime cloudfront-js-2.0). It runs on the storage
// behaviors only, before the request reaches the bucket origin.
function handler(event) {
  var request = event.request;

  // The behavior path pattern (for example /files/*) is not part of the object key: drop the first path segment,
  // keeping every other byte of the uri as the viewer sent it. '/files' and '/files/' become '/'.
  request.uri = request.uri.replace(/^\/[^\/]+/, '') || '/';

  // The signed-URL parameters are consumed by CloudFront; S3 never needs them. The response-content-* overrides stay.
  var qs = request.querystring;
  delete qs['Expires'];
  delete qs['Signature'];
  delete qs['Key-Pair-Id'];
  delete qs['Policy'];

  return request;
}
