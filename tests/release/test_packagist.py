"""Offline tests for first publication, subsequent updates and retries."""
from unittest import TestCase, main
from unittest.mock import patch

import packagist as api

TAG, SHA = "v0.4.2", "a" * 40
EXISTING = {"package": {"repository": api.REPO}}
INDEX = {"packages": {api.NAME: [{
    "version": TAG, "type": "php-ext", "source": {"url": api.REPO + ".git", "reference": SHA},
    "dist": {"reference": SHA},
}]}}


class Publication(TestCase):
    @patch("packagist.time.sleep")
    def test_publish(self, sleep):
        for current, action in ((None, "create"), (EXISTING, "update")):
            with patch("packagist.request", side_effect=[None, current, {"status": "success"}, None, INDEX]) as http:
                api.publish(TAG, SHA)
                self.assertEqual(http.call_args_list[2].args, ("packagist.org", f"/api/{action}-package"))
                self.assertEqual([call.kwargs for call in http.call_args_list], [{}, {}, {"method": "POST", "repository": api.REPO}, {}, {}])

    @patch("packagist.time.sleep")
    def test_move_and_publish_library(self, sleep):
        old = {"package": {"repository": api.OLD_REPO}}
        with patch("packagist.request", side_effect=[None, old, {"status": "success"}, {"status": "success"}, INDEX]) as http:
            api.publish(TAG, SHA)
            self.assertEqual(http.call_args_list[2].kwargs, {"method": "PUT", "repository": api.REPO})
        url = "https://github.com/" + api.STUBS
        library = {"packages": {api.STUBS: [{"version": TAG, "type": "library",
                                             "source": {"url": url, "reference": SHA}, "dist": {"reference": SHA}}]}}
        with patch("packagist.request", side_effect=[None, None, {"status": "success"}, library]) as http:
            api.publish(TAG, SHA, api.STUBS)
            self.assertEqual(http.call_args_list[2].kwargs, {"method": "POST", "repository": url})

    def test_retry(self):
        with patch("packagist.request", return_value=INDEX) as http:
            api.publish(TAG, SHA)
            http.assert_called_once_with("repo.packagist.org", f"/p2/{api.NAME}.json")

    def test_mismatch(self):
        with patch("packagist.request", return_value=INDEX), self.assertRaises(ValueError):
            api.publish(TAG, "b" * 40)
        with patch("packagist.request", side_effect=[None, {"package": {"repository": "elsewhere"}}]), self.assertRaises(ValueError):
            api.publish(TAG, SHA)


if __name__ == "__main__":
    main()
